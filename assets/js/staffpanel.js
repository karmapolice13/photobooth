/* globals boothCash photoBooth photoboothPreview photoboothTools remoteBuzzerClient rotaryController virtualKeyboard */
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
    let paper = null;
    let paperRequest = 0;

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

    // Staff start and end events on the page Events, because that needs the admin login.
    const showEvent = ({ event = null, event_problem: problem = null, paper = null }) => {
        let text = translate('event_staff_shop');
        if (event) {
            const since = new Date(event.since * 1000);
            const isToday = since.toDateString() === new Date().toDateString();
            const values = {
                name: event.name,
                time: since.toLocaleString([], {
                    ...(isToday ? {} : { day: 'numeric', month: 'short' }),
                    hour: '2-digit',
                    minute: '2-digit'
                })
            };
            text = translate('event_staff_running').replace(/\{(name|time)\}/g, (match, key) => values[key]);
        }
        elements.event.textContent = text;
        const notes = [
            ...(problem === null ? [] : [translate('event_staff_' + problem)]),
            ...(paper === null ? [] : [translate('event_staff_paper_' + paper)])
        ];
        elements.eventProblem.hidden = notes.length === 0;
        elements.eventProblem.textContent = notes.join(' ');
    };

    // The server knows the limits. Without a value, there is no warning.
    const showDisk = (disk) => {
        const isLow = ['low', 'very_low'].includes(disk?.state);
        elements.disk.hidden = !isLow;
        if (isLow) {
            const megabytes = Math.floor(disk.free / 1024 ** 2);
            const free =
                megabytes < 1024 ? megabytes + ' MB' : (Math.floor((megabytes * 10) / 1024) / 10).toFixed(1) + ' GB';
            elements.disk.dataset.state = disk.state;
            elements.diskTitle.textContent = translate('disk_' + disk.state);
            elements.diskNote.textContent = translate('disk_free').replace('%s', free) + ' ' + translate('disk_help');
        }
    };

    const showBackup = (isOld) => {
        elements.backup.hidden = !isOld;
        if (isOld) {
            elements.backupTitle.textContent = translate('staff_backup_title');
            elements.backupNote.textContent = translate('staff_backup_note');
        }
    };

    // Only while guests pay with cash, see cash.js
    const showCash = (cash) => {
        if (!panel || !elements.cash || !cash) {
            return;
        }
        const format = (pesos) => '₱' + Number(pesos).toLocaleString('en-US');
        elements.cashCredit.textContent = format(cash.credit);
        elements.cashGive.hidden = cash.missing === null;
        elements.cashGive.querySelector('.dialog-button--label').textContent = translate(
            cash.prints > 0 ? 'staff_cash_give_print' : 'staff_cash_give'
        );
        elements.cashClear.hidden = cash.visit || cash.credit === 0;
    };

    const onCash = ({ detail }) => showCash(detail);

    const changeCash = async (action, question, label) => {
        if (!(await photoboothTools.confirm(translate(question), label)) || !panel) {
            return;
        }
        try {
            const { cash } = await photoboothTools.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/cash.php',
                dataType: 'json',
                timeout: 15000,
                data: { action }
            });
            if (cash) {
                boothCash.use(cash);
            }
        } catch (xhr) {
            handleFailure(xhr);
        }
    };

    const buildCash = () => {
        if (typeof boothCash === 'undefined') {
            return [];
        }
        elements.cash = create('section', 'staff-panel__cash');
        elements.cashCredit = create('strong');
        const credit = create('p', '', translate('staff_cash_credit') + ' ');
        credit.setAttribute('role', 'status');
        credit.append(elements.cashCredit);
        elements.cashGive = createButton('staff_cash_give', 'fa fa-gift', () =>
            changeCash('give', 'staff_cash_give_confirm', 'staff_cash_give_short')
        );
        elements.cashClear = createButton('staff_cash_clear', 'fa fa-eraser', () =>
            changeCash('clear', 'staff_cash_clear_confirm', 'staff_cash_clear')
        );
        elements.cashClear.dataset.severity = 'secondary';
        const buttons = create('div', 'staff-panel__cash-buttons');
        buttons.append(elements.cashGive, elements.cashClear);
        elements.cash.append(create('h3', '', translate('cash_title')), credit, buttons);

        return [elements.cash];
    };

    const buildWarning = (name) => {
        const section = create('section', 'staff-panel__disk');
        section.setAttribute('role', 'alert');
        section.hidden = true;
        const icon = create('i', 'fa fa-triangle-exclamation');
        icon.setAttribute('aria-hidden', 'true');
        elements[name + 'Title'] = create('span');
        elements[name + 'Note'] = create('p');
        const title = create('h3');
        title.append(icon, ' ', elements[name + 'Title']);
        section.append(title, elements[name + 'Note']);
        elements[name] = section;

        return section;
    };

    const update = (data) => {
        if (panel) {
            showDisk(data.disk);
            showBackup(data.backup_old);
            showEvent(data);
            showOutbox(data.outbox);
            showPhotos(data.photos);
            if (typeof boothCash !== 'undefined') {
                showCash(boothCash.getStatus());
            }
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

    // The server writes the mark when the page loads. Only staff can change it afterwards.
    const markLock = (isNotice) =>
        // Without the lock, the hidden corner has the mark.
        document.querySelectorAll('.staff-lock, .adminshortcut--staff').forEach((lockButton) => {
            const name = lockButton.matches('.staff-lock') ? 'staff-lock' : 'adminshortcut';
            lockButton.classList.toggle(name + '--notice', isNotice);
            lockButton.setAttribute('aria-label', translate(isNotice ? 'staff_panel_notice' : 'staff_panel'));
        });

    const showPaper = (status) => {
        paper = status;
        const { state, sheets = null, warning = 0, damaged = false } = status;
        const isCounting = sheets !== null;
        elements.paper.dataset.state = damaged ? 'damaged' : state;
        elements.paperSheets.textContent = isCounting ? sheets.toLocaleString() : '';
        elements.paperUnit.textContent = isCounting
            ? translate('staff_paper_left' + (['_none', '_one'][sheets] ?? '')).replace(
                  '%s',
                  (sheets * 2).toLocaleString()
              )
            : '';
        elements.paperCount.hidden = !isCounting;
        elements.paperIcon.className = 'fa fa-triangle-exclamation';
        elements.paperIcon.hidden = !damaged && !['low', 'empty', 'error'].includes(state);
        const title = damaged ? 'damaged' : state;
        elements.paperTitle.textContent = translate('staff_paper_' + title);
        elements.paperTitle.hidden = title === 'off';
        elements.paperNote.textContent = translate(
            sheets > 0 ? 'staff_paper_strips' : 'staff_paper_' + title + '_note'
        );
        elements.paperNote.hidden = !['ok', 'low', 'empty', 'off'].includes(title);

        // The focus must not get lost with a button that disappears.
        const focused = elements.paperButtons.find(([button]) => button === document.activeElement)?.[0];
        elements.paperButtons.forEach(([button, states]) => {
            button.hidden = !states.includes(state);
        });
        elements.paperWarning.querySelector('.dialog-button--label').textContent =
            translate('staff_paper_warning') + ' ' + warning.toLocaleString();
        if (focused?.hidden) {
            elements.paperButtons.find(([button]) => !button.hidden)?.[0].focus();
        }
        if (state !== 'error' && state !== 'loading') {
            markLock(damaged || state === 'low' || state === 'empty');
        }
    };

    /*
     * Each request keeps the staff access open, so this runs only when staff do something, never by a timer.
     */
    const requestPaper = async (data = null) => {
        paperRequest++;
        const current = paperRequest;
        const url = environment.publicFolders.api + '/paper.php';
        elements.paper.setAttribute('aria-busy', 'true');
        let status = { state: 'error' };
        try {
            status = data
                ? await photoboothTools.ajaxWithCsrf({ method: 'POST', url, dataType: 'json', data, timeout: 15000 })
                : await $.ajax({ method: 'GET', url, dataType: 'json', cache: false, timeout: 15000 });
        } catch (xhr) {
            if (panel && xhr.status === 403) {
                api.close();
                showError('error');
            }
        }
        // An older answer must not replace a newer one, for example after a print.
        if (panel && current === paperRequest) {
            elements.paper.removeAttribute('aria-busy');
            showPaper(status);
        }
    };

    /** Resolves with a number, or with null when the dialog is cancelled. */
    const askNumber = (prompt, hint, confirmLabel) =>
        new Promise((resolve) => {
            const dialog = create('dialog', 'dialog rotarygroup print-pin-dialog staff-number');
            dialog.setAttribute('aria-labelledby', 'staff-number-label');
            const form = create('form');
            form.method = 'dialog';
            form.autocomplete = 'off';
            const field = create('div', 'dialog-message');
            const text = create('div');
            const label = create('label', '', translate(prompt));
            label.id = 'staff-number-label';
            label.htmlFor = 'staff-number-input';
            const input = create('input', 'form-input');
            input.id = label.htmlFor;
            input.type = 'text';
            // The booth has its own keys, so the keyboard of Windows stays away.
            input.inputMode = 'none';
            input.autocomplete = 'off';
            input.maxLength = 5;
            input.autofocus = true;
            const note = create('p', '', hint);
            note.id = 'staff-number-note';
            input.setAttribute('aria-describedby', note.id);
            text.append(label, input, note);
            const keypad = create('div');
            keypad.id = 'staff-number-keypad';
            field.append(text, keypad);

            const confirm = photoboothTools.button.create(confirmLabel, 'fa fa-check', 'default', 'dialog-');
            confirm.value = 'confirm';
            const cancel = photoboothTools.button.create('cancel', 'fa fa-times', 'secondary', 'dialog-');
            const buttons = create('div', 'dialog-buttonbar');
            buttons.append(confirm, cancel);
            form.append(field, buttons);
            dialog.append(form);

            const check = () => {
                input.value = input.value.replace(/\D/g, '');
                confirm.disabled = input.value === '';
            };
            input.addEventListener('input', check);
            keypad.addEventListener('click', check);
            check();
            dialog.addEventListener('close', () => {
                dialog.remove();
                resolve(dialog.returnValue === 'confirm' && input.value !== '' ? Number(input.value) : null);
            });

            document.body.append(dialog);
            virtualKeyboard.initialize('numeric', '#staff-number-input', '#staff-number-keypad');
            keypad.querySelectorAll('button').forEach((button) => button.classList.add('rotaryfocus'));
            const backspace = keypad.querySelector('.backspace');
            const icon = create('i', 'fa fa-chevron-left');
            icon.setAttribute('aria-hidden', 'true');
            backspace.replaceChildren(icon);
            backspace.setAttribute('aria-label', translate('delete'));
            dialog.showModal();
        });

    const changePaper = async (action, prompt, hint) => {
        const number = await askNumber(prompt, hint, 'save');
        if (number !== null && panel) {
            await requestPaper({ action, [action]: number });
        }
    };

    const turnPaperOff = async () => {
        if (
            (await photoboothTools.confirm(translate('staff_paper_turn_off_confirm'), 'staff_paper_turn_off')) &&
            panel
        ) {
            await requestPaper({ action: 'off' });
        }
    };

    const buildPaper = () => {
        const section = create('section', 'staff-panel__paper');
        elements.paper = section;
        const status = create('div', 'staff-panel__paper-status');
        status.setAttribute('role', 'status');
        elements.paperCount = create('p', 'staff-panel__sheets');
        elements.paperSheets = create('strong');
        elements.paperUnit = create('span');
        elements.paperCount.append(elements.paperSheets, ' ', elements.paperUnit);
        const state = create('p', 'staff-panel__paper-state');
        elements.paperIcon = create('i');
        elements.paperIcon.setAttribute('aria-hidden', 'true');
        elements.paperTitle = create('span');
        state.append(elements.paperIcon, elements.paperTitle);
        elements.paperNote = create('p');
        status.append(elements.paperCount, state, elements.paperNote);

        const howMany = translate('staff_paper_ask_note');
        const counting = ['ok', 'low', 'empty'];
        const button = (label, icon, states, onClick, isQuiet = true) => {
            const element = createButton(label, icon, () => {
                if (!section.hasAttribute('aria-busy')) {
                    onClick();
                }
            });
            if (isQuiet) {
                element.dataset.severity = 'secondary';
            }

            return [element, states];
        };
        elements.paperButtons = [
            button(
                'staff_paper_count',
                'fa fa-list-ol',
                ['off'],
                () => changePaper('sheets', 'staff_paper_ask_count', howMany),
                false
            ),
            button(
                'staff_paper_new',
                'fa fa-box-open',
                counting,
                () => changePaper('sheets', 'staff_paper_ask_new', howMany),
                false
            ),
            button('staff_paper_correct', 'fa fa-pen', counting, () =>
                changePaper(
                    'sheets',
                    'staff_paper_ask_correct',
                    translate('staff_paper_ask_correct_note').replace('%s', paper.sheets.toLocaleString())
                )
            ),
            button('staff_paper_warning', 'fa fa-bell', counting, () =>
                changePaper(
                    'warning',
                    'staff_paper_ask_warning',
                    translate('staff_paper_ask_warning_note').replace('%s', paper.warning.toLocaleString())
                )
            ),
            button('staff_paper_turn_off', 'fa fa-power-off', counting, turnPaperOff),
            button('staff_paper_retry', config.icons.refresh, ['error'], () => requestPaper())
        ];
        elements.paperWarning = elements.paperButtons[3][0];
        const buttons = create('div', 'staff-panel__paper-buttons');
        buttons.append(...elements.paperButtons.map(([element]) => element));
        section.append(create('h3', '', translate('staff_paper')), status, buttons);
        showPaper({ state: 'loading' });

        return section;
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
                // The print took sheets.
                requestPaper();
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
        // A strip that guests want to continue after a crash is still offered.
        photoboothTools.reloadPage(true, { endPrintSession: true, endStrip: false });
    };

    const build = () => {
        panel = create('dialog', 'dialog rotarygroup staff-panel');
        panel.id = 'staffPanel';
        panel.setAttribute('aria-labelledby', 'staffPanelTitle');
        const title = create('h2', 'staff-panel__title', translate('staff_panel'));
        title.id = 'staffPanelTitle';
        const content = create('div', 'staff-panel__content');
        elements = {};
        const head = create('div', 'staff-panel__head');
        const eventText = create('div', 'staff-panel__event');
        elements.event = create('p');
        elements.eventProblem = create('p', 'staff-panel__error');
        elements.eventProblem.setAttribute('role', 'alert');
        eventText.append(elements.event, elements.eventProblem, create('small', '', translate('event_staff_where')));
        head.append(title, eventText);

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
        photos.append(
            buildWarning('disk'),
            buildWarning('backup'),
            ...buildCash(),
            buildPaper(),
            create('h3', '', translate('staff_photos')),
            elements.photos
        );

        elements.outbox = create('section', 'staff-panel__outbox');
        const outboxText = create('div');
        elements.outboxState = create('p');
        elements.outboxState.setAttribute('role', 'status');
        elements.retry = createButton('staff_outbox_retry', 'fa fa-paper-plane', sendOutbox);
        elements.outboxReason = create('p', 'staff-panel__reason');
        elements.outboxDropped = create('p', 'staff-panel__reason');
        outboxText.append(
            create('h3', '', translate('staff_outbox')),
            elements.outboxState,
            elements.outboxReason,
            elements.outboxDropped
        );
        elements.outbox.append(outboxText, elements.retry);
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
        panel.append(head, content, buttons);

        panel.addEventListener('cancel', (event) => {
            event.preventDefault();
            // The camera list sends the same event when it is closed.
            if (event.target === panel) {
                api.close();
            }
        });
        document.addEventListener('photobooth:camera', showCamera);
        document.addEventListener('photobooth:cash', onCash);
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
        requestPaper();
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
        document.removeEventListener('photobooth:cash', onCash);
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
