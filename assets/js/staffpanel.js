/* globals photoBooth photoboothPreview photoboothTools remoteBuzzerClient rotaryController */
/* exported staffPanel */

// Opened with six taps in the hidden corner and the staff PIN, see adminshortcut.js.
// eslint-disable-next-line no-unused-vars
const staffPanel = (function () {
    const IDLE_MS = 2 * 60 * 1000;
    const PIN_IDLE_MS = 30 * 1000;
    const ERROR_MS = 3000;
    const PIN_ERRORS = ['print_unlock_pin_invalid', 'print_unlock_pin_throttled'];

    const api = {};
    // Covers the PIN dialog and prints too, when the panel itself is not shown.
    let active = false;
    let panel = null;
    let elements = {};
    let idleTimer = null;
    let cameraWasIdle = false;
    let sending = false;

    const translate = (key) => photoboothTools.getTranslation(key);

    const create = (tag, className = '', text = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text;

        return element;
    };

    const createButton = (label, icon, onClick) => {
        const button = photoboothTools.button.create(label, icon, 'default', 'dialog-');
        button.type = 'button';
        button.addEventListener('click', onClick);

        return button;
    };

    const request = (action, data = {}) =>
        photoboothTools.ajaxWithCsrf({
            method: 'POST',
            url: environment.publicFolders.api + '/staff.php',
            dataType: 'json',
            data: { action, ...data }
        });

    // The access ends by itself when the server cannot be reached.
    const lock = () => request('lock').catch(() => null);

    const showError = (key) => {
        photoboothTools.overlay.showError(translate(key));
        setTimeout(() => photoboothTools.overlay.close(), ERROR_MS);
    };

    // Guests may find the corner too, so nothing stays open when it is left alone.
    const resetIdleTimer = () => {
        clearTimeout(idleTimer);
        idleTimer = setTimeout(
            () => {
                document.querySelectorAll('dialog.dialog[open]').forEach((dialog) => {
                    if (dialog.classList.contains('print-pin-dialog')) {
                        dialog.close();
                    } else if (dialog !== panel) {
                        dialog.dispatchEvent(new Event('cancel'));
                    }
                });
                api.close();
            },
            panel ? IDLE_MS : PIN_IDLE_MS
        );
    };

    const setActive = (isActive) => {
        active = isActive;
        ['pointerdown', 'keydown'].forEach((name) =>
            isActive
                ? document.addEventListener(name, resetIdleTimer, true)
                : document.removeEventListener(name, resetIdleTimer, true)
        );
        clearTimeout(idleTimer);
    };

    const usesBrowserCamera = () => config.preview.mode === 'device_cam';

    const showCamera = () => {
        if (!elements.video) {
            return;
        }
        const { status, error } = photoboothPreview.state;
        elements.cameraState.textContent = translate(
            error ? 'camera_error_' + error : status === 'live' ? 'staff_camera_live' : 'camera_waiting'
        );
        elements.cameraState.classList.toggle('staff-panel__error', Boolean(error));
        if (elements.video.srcObject !== photoboothPreview.stream) {
            elements.video.srcObject = photoboothPreview.stream ?? null;
        }
        if (status === 'live') {
            listCameras();
        }
    };

    const listCameras = async () => {
        const { select } = elements;
        const preferred = photoboothPreview.getPreferredCamera();
        const cameras = await photoboothPreview.listCameras();
        const options = [new Option(translate('camera_default'), '')];
        cameras.forEach(({ deviceId, label }, index) =>
            options.push(new Option(label || translate('staff_camera') + ' ' + (index + 1), deviceId))
        );
        select.replaceChildren(...options);
        const current = cameras.find(
            ({ deviceId, label }) => deviceId === preferred.id || (preferred.label && label === preferred.label)
        );
        select.value = current?.deviceId ?? '';
    };

    const showOutbox = ({ enabled, pending, reason = null, dropped = 0 }) => {
        elements.outbox.hidden = !enabled && pending === 0 && dropped === 0;
        elements.outboxState.textContent = translate('staff_outbox_waiting') + ' ' + pending;
        elements.outboxReason.hidden = pending === 0 || reason === null;
        elements.outboxReason.textContent = reason === null ? '' : translate('qr_download:reason_' + reason);
        elements.outboxDropped.hidden = dropped === 0;
        elements.outboxDropped.textContent = translate('staff_outbox_dropped').replace('%s', dropped);
        elements.retry.disabled = sending || pending === 0;
    };

    const showPhotos = (photos) => {
        elements.photos.replaceChildren(
            ...photos.map(({ name, thumb, time }) => {
                const label = new Date(time * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                const button = create('button', 'staff-panel__photo rotaryfocus');
                button.type = 'button';
                button.setAttribute('aria-label', translate('staff_photos') + ' ' + label);
                const image = create('img');
                image.src = thumb;
                image.alt = '';
                button.append(image, create('span', '', label));
                button.addEventListener('click', () => print(name));

                return button;
            })
        );
        if (photos.length === 0) {
            elements.photos.append(create('p', '', translate('staff_photos_empty')));
        }
    };

    const update = (data) => {
        if (panel) {
            showOutbox(data.outbox);
            showPhotos(data.photos);
        }
    };

    const handleFailure = (xhr) => {
        if (!panel) {
            return;
        }
        // After a server restart or a long pause the PIN is needed again.
        if (xhr.status === 403) {
            api.close();
        }
        showError('error');
    };

    // The page shows print messages below every dialog, so the panel makes room for them.
    const hide = () => {
        panel.close();
        panel.remove();
    };

    const show = () => {
        document.body.append(panel);
        panel.showModal();
        resetIdleTimer();
    };

    const print = async (name) => {
        const copies = Number(await photoboothTools.chooseCopies({ staff: true }));
        if (!panel || !(copies > 0) || photoboothTools.isPrinting) {
            return;
        }
        clearTimeout(idleTimer);
        hide();
        const finish = () => {
            if (typeof remoteBuzzerClient !== 'undefined') {
                remoteBuzzerClient.inProgress(false);
            }
            if (active) {
                show();
            }
        };
        photoboothTools.printImage(name, copies, finish, { staff: true });
    };

    const sendOutbox = async () => {
        sending = true;
        elements.retry.disabled = true;
        elements.outboxState.textContent = translate('staff_outbox_sending');
        try {
            const { busy } = await request('retry');
            if (busy) {
                elements.outboxState.textContent = translate('staff_outbox_busy');
                await new Promise((resolve) => setTimeout(resolve, ERROR_MS));
            } else {
                // A failed request shows up as items that still wait.
                await photoBooth.sendOutbox().catch(() => null);
            }
            sending = false;
            if (panel) {
                update(await request('status'));
            }
        } catch (xhr) {
            sending = false;
            handleFailure(xhr);
        }
    };

    const reload = async () => {
        await lock();
        // Staff can free a booth whose last guest left without "Done".
        photoboothTools.reloadPage(true, { endPrintSession: true });
    };

    const build = () => {
        panel = create('dialog', 'dialog rotarygroup staff-panel');
        panel.id = 'staffPanel';
        panel.setAttribute('aria-labelledby', 'staffPanelTitle');
        const title = create('h2', 'staff-panel__title', translate('staff_panel'));
        title.id = 'staffPanelTitle';
        const content = create('div', 'staff-panel__content');
        elements = {};

        if (usesBrowserCamera()) {
            const camera = create('section', 'staff-panel__camera');
            elements.video = create('video');
            elements.video.autoplay = true;
            elements.video.muted = true;
            elements.video.playsInline = true;
            elements.cameraState = create('p');
            elements.cameraState.setAttribute('role', 'status');
            elements.select = create('select', 'form-input');
            elements.select.id = 'staffPanelCamera';
            elements.select.setAttribute('aria-label', translate('camera_choose'));
            elements.select.addEventListener('change', () => {
                const { value, selectedOptions } = elements.select;
                photoboothPreview.selectCamera(value, value ? selectedOptions[0].text : '');
            });
            camera.append(
                create('h3', '', translate('staff_camera')),
                elements.video,
                elements.cameraState,
                elements.select,
                createButton('staff_camera_restart', config.icons.refresh, () => photoboothPreview.retry())
            );
            content.append(camera);
        }

        const photos = create('section', 'staff-panel__prints');
        elements.photos = create('div', 'staff-panel__photos');
        photos.append(create('h3', '', translate('staff_photos')), elements.photos);

        elements.outbox = create('section', 'staff-panel__outbox');
        elements.outboxState = create('p');
        elements.outboxState.setAttribute('role', 'status');
        elements.retry = createButton('staff_outbox_retry', 'fa fa-paper-plane', sendOutbox);
        elements.outboxReason = create('p', 'staff-panel__reason');
        elements.outboxDropped = create('p', 'staff-panel__reason');
        elements.outbox.append(
            create('h3', '', translate('staff_outbox')),
            elements.outboxState,
            elements.outboxReason,
            elements.outboxDropped,
            elements.retry
        );
        photos.append(elements.outbox);
        content.append(photos);

        const buttons = create('div', 'dialog-buttonbar');
        buttons.append(
            createButton('staff_reload', config.icons.refresh, reload),
            createButton('staff_settings', 'fa fa-cog', async () => {
                await lock();
                photoboothTools.navigate('login');
            }),
            // Ends the staff session and closes the panel
            createButton('staff_lock', 'fa fa-lock', () => api.close())
        );
        buttons.lastElementChild.dataset.severity = 'secondary';
        panel.append(title, content, buttons);

        panel.addEventListener('cancel', (event) => {
            event.preventDefault();
            // The camera list sends the same event when it is closed.
            if (event.target === panel) {
                api.close();
            }
        });
        document.addEventListener('photobooth:camera', showCamera);
    };

    api.isOpen = () => active;

    api.open = async function () {
        if (active || photoboothTools.isNavigating) {
            return;
        }
        setActive(true);
        resetIdleTimer();
        const pin = await photoboothTools.askPin('staff_pin_prompt', 'staff_open');
        if (pin === null) {
            setActive(false);

            return;
        }

        photoboothTools.overlay.showWaiting(translate('wait_message'));
        let data;
        try {
            data = await request('unlock', { pin });
            photoboothTools.overlay.close();
        } catch (xhr) {
            setActive(false);
            const error = xhr.responseJSON?.error;
            showError(PIN_ERRORS.includes(error) ? error : 'error');

            return;
        }

        build();
        update(data);
        show();
        if (usesBrowserCamera()) {
            cameraWasIdle = photoboothPreview.state.status === 'idle';
            photoboothPreview.initializeMedia();
            showCamera();
        }
    };

    api.close = function () {
        if (!panel) {
            return;
        }
        document.removeEventListener('photobooth:camera', showCamera);
        if (elements.video) {
            elements.video.srcObject = null;
            // Leave the camera alone when guests are using it.
            if (cameraWasIdle && !photoBooth.takingPic) {
                photoboothPreview.stopVideo();
            }
        }
        hide();
        panel = null;
        setActive(false);
        lock();
        rotaryController.focusSet('.stage--active');
    };

    // Quiet button in a corner of the start page
    document.addEventListener('click', (event) => {
        if (event.target.closest?.('.staff-lock')) {
            api.open();
        }
    });

    return api;
})();
