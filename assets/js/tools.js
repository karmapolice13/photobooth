/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals remoteBuzzerClient csrf virtualKeyboard */
const photoboothTools = (function () {
    // vars
    const notificationTimeout = config.ui.notification_timeout * 1000,
        // The pages of the admin panel need more texts and have this file in main.admin.js, without the attribute.
        textsFor = document.currentScript?.dataset.texts ?? '',
        api = {};

    api.translations = null;
    // Ends when the texts are loaded.
    api.ready = null;
    api.sounds = null;
    api.isPrinting = false;
    // Ends once the running print has reached the printer or failed.
    api.printJob = null;
    api.isChoosingCopies = false;
    api.csrfRefreshPromise = null;
    api.csrfReloadScheduled = false;
    api.isNavigating = false;
    // True while the server may keep an unfinished strip of this guest, set by core.js
    api.hasUnfinishedStrip = false;

    api.hasCsrf = function () {
        return typeof csrf !== 'undefined' && typeof csrf.key === 'string' && typeof csrf.token === 'string';
    };

    api.getCsrfErrorMessage = function () {
        return 'Invalid CSRF token';
    };

    api.isCsrfErrorText = function (text) {
        if (typeof text !== 'string' || text === '') {
            return false;
        }

        return text.toLowerCase().includes(api.getCsrfErrorMessage().toLowerCase());
    };

    api.extractErrorMessage = function (payload) {
        if (!payload) {
            return '';
        }

        if (typeof payload === 'string') {
            return payload;
        }

        if (typeof payload.error === 'string') {
            return payload.error;
        }

        return '';
    };

    api.isCsrfErrorResponse = function (xhr) {
        if (!xhr || xhr.status !== 403) {
            return false;
        }

        const jsonMessage = api.extractErrorMessage(xhr.responseJSON);
        const textMessage = typeof xhr.responseText === 'string' ? xhr.responseText : '';

        return api.isCsrfErrorText(jsonMessage) || api.isCsrfErrorText(textMessage);
    };

    api.syncCsrfValue = function (csrfPayload) {
        if (!api.hasCsrf()) {
            return false;
        }

        if (!csrfPayload || typeof csrfPayload !== 'object') {
            return false;
        }

        if (typeof csrfPayload.key === 'string' && csrfPayload.key !== '') {
            csrf.key = csrfPayload.key;
        }

        if (typeof csrfPayload.token === 'string' && csrfPayload.token !== '') {
            csrf.token = csrfPayload.token;
            return true;
        }

        return false;
    };

    const addCsrfToUrl = function (url) {
        if (!api.hasCsrf()) {
            return url;
        }
        const u = new URL(url, window.location.origin);
        u.searchParams.set(csrf.key, csrf.token);
        return u.toString();
    };

    api.addCsrfToPayload = function (payload = {}) {
        if (!api.hasCsrf()) {
            return payload;
        }

        const csrfKey = csrf.key;
        const csrfToken = csrf.token;

        if (payload instanceof FormData) {
            if (typeof payload.set === 'function') {
                payload.set(csrfKey, csrfToken);
            } else {
                if (typeof payload.delete === 'function') {
                    payload.delete(csrfKey);
                }
                payload.append(csrfKey, csrfToken);
            }
            return payload;
        }

        if (payload instanceof URLSearchParams) {
            payload.set(csrfKey, csrfToken);
            return payload;
        }

        if (typeof payload === 'string') {
            const params = new URLSearchParams(payload);
            params.set(csrfKey, csrfToken);
            return params.toString();
        }

        if (payload === null || typeof payload === 'undefined') {
            return { [csrfKey]: csrfToken };
        }

        if (typeof payload === 'object') {
            return {
                ...payload,
                [csrfKey]: csrfToken
            };
        }

        return payload;
    };

    api.refreshCsrfToken = async function () {
        if (!api.hasCsrf()) {
            return false;
        }

        if (api.csrfRefreshPromise) {
            return api.csrfRefreshPromise;
        }

        api.csrfRefreshPromise = fetch(environment.publicFolders.api + '/csrf.php', {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(async (response) => {
                if (!response.ok) {
                    return false;
                }

                const csrfPayload = await response.json();
                return api.syncCsrfValue(csrfPayload);
            })
            .catch(() => false)
            .finally(() => {
                api.csrfRefreshPromise = null;
            });

        return api.csrfRefreshPromise;
    };

    api.handleCsrfMismatch = function (context = '') {
        if (api.csrfReloadScheduled) {
            return;
        }

        api.csrfReloadScheduled = true;
        const message = api.getTranslation('csrf_session_reloading');
        api.console.log('ERROR: CSRF token mismatch', context);
        api.overlay.showWarning(message);
        setTimeout(() => {
            api.reloadPage();
        }, 750);
    };

    api.ajaxWithCsrf = function (ajaxOptions, retryOnCsrf = true) {
        const requestOptions = {
            ...ajaxOptions,
            data: api.addCsrfToPayload(ajaxOptions.data)
        };

        const deferred = $.Deferred();

        $.ajax(requestOptions)
            .done((data, textStatus, jqXHR) => {
                deferred.resolve(data, textStatus, jqXHR);
            })
            .fail((xhr, textStatus, errorThrown) => {
                if (retryOnCsrf && api.isCsrfErrorResponse(xhr)) {
                    api.refreshCsrfToken()
                        .then((refreshed) => {
                            if (!refreshed) {
                                api.handleCsrfMismatch(requestOptions.url || 'unknown');
                                deferred.reject(xhr, textStatus, errorThrown);
                                return;
                            }

                            api.ajaxWithCsrf(ajaxOptions, false)
                                .done((retryData, retryStatus, retryXhr) => {
                                    deferred.resolve(retryData, retryStatus, retryXhr);
                                })
                                .fail((retryErrXhr, retryErrStatus, retryErrThrown) => {
                                    if (api.isCsrfErrorResponse(retryErrXhr)) {
                                        api.handleCsrfMismatch(requestOptions.url || 'unknown');
                                    }
                                    deferred.reject(retryErrXhr, retryErrStatus, retryErrThrown);
                                });
                        })
                        .catch(() => {
                            api.handleCsrfMismatch(requestOptions.url || 'unknown');
                            deferred.reject(xhr, textStatus, errorThrown);
                        });
                    return;
                }

                deferred.reject(xhr, textStatus, errorThrown);
            });

        return deferred.promise();
    };

    const isServerReachable = async function () {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 5000);
        try {
            const response = await fetch(environment.publicFolders.api + '/csrf.php', {
                cache: 'no-store',
                credentials: 'same-origin',
                signal: controller.signal
            });

            // Check the content too, because a captive portal answers every request.
            return response.ok && (await response.text()).includes('"token"');
        } catch {
            return false;
        } finally {
            clearTimeout(timeout);
        }
    };

    const showReconnecting = function () {
        if (document.querySelector('.overlay--reconnecting')) {
            return;
        }
        const element = document.createElement('div');
        element.className = 'overlay overlay--interactive overlay--reconnecting';
        element.setAttribute('role', 'status');
        const icon = document.createElement('i');
        icon.className = config.icons?.spinner ?? '';
        const text = document.createElement('p');
        text.textContent = api.translations?.reconnecting ?? 'Connection lost. Reconnecting...';
        element.append(icon, text);
        document.body.append(element);
    };

    /*
     * Leave the page only while the server answers. A kiosk would otherwise be stuck on
     * the error page of the browser. Leaving would also stop a print that was just started.
     */
    api.navigate = async function (url, { endPrintSession = false, endStrip = endPrintSession } = {}) {
        if (api.isNavigating) {
            return;
        }
        api.isNavigating = true;
        await Promise.race([api.printJob, new Promise((resolve) => setTimeout(resolve, 15000))]);

        const slowTimer = setTimeout(showReconnecting, 1000);
        while (!(await isServerReachable())) {
            showReconnecting();
            await new Promise((resolve) => setTimeout(resolve, 3000));
        }
        clearTimeout(slowTimer);
        await Promise.all([endPrintSession && api.endPrintSession(), endStrip && api.endStrip()]);
        window.location.href = url;
    };

    // The browser can restore this page from memory when going back.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            api.isNavigating = false;
            document.querySelector('.overlay--reconnecting')?.remove();
        }
    });

    api.initialize = async function () {
        try {
            const load = async (file) => {
                const response = await fetch(addCsrfToUrl(environment.publicFolders.api + file), { cache: 'no-store' });
                return response.json();
            };
            // One of them is still used if the other one fails.
            const results = await Promise.allSettled([
                load('/translations.php' + (textsFor ? '?for=' + textsFor : '')),
                load('/sounds.php')
            ]);
            this.translations = results[0].value ?? this.translations;
            this.sounds = results[1].value ?? this.sounds;
            const failed = results.find((result) => result.status === 'rejected');
            if (failed) {
                throw failed.reason;
            }
        } catch (error) {
            this.console.log('ERROR: Loading translations or sounds failed.', String(error));
            // Reload once the server is back. If it is reachable, a reload would only fail again.
            if (!(await isServerReachable())) {
                this.reloadPage();
            }
        }
        this.registerEvents();
    };

    api.registerEvents = () => {
        document.querySelectorAll('[data-command]').forEach((button) => {
            button.addEventListener('click', (event) => {
                const target = event.currentTarget;
                const data = target.dataset;

                // Check if command is in list of supported events
                // This can be dropped after all actions are migrated
                if (!['remotebuzzer', 'reload'].includes(data.command)) {
                    return;
                }

                event.preventDefault();
                event.stopImmediatePropagation();

                const name = 'photobooth.' + data.command;
                const detail = {
                    trigger: target,
                    data: Object.assign({}, data)
                };

                api.console.log('dispatch: ' + name);
                const customEvent = new CustomEvent(name, { detail: detail });
                document.dispatchEvent(customEvent);
            });
        });

        document.addEventListener('photobooth.remotebuzzer', (event) => {
            api.getRequest(
                window.location.protocol +
                    '//' +
                    config.remotebuzzer.serverip +
                    ':' +
                    config.remotebuzzer.port +
                    '/commands/' +
                    event.detail.data.action
            );
        });

        document.addEventListener('photobooth.reload', () => {
            api.reloadPage(true);
        });
    };

    api.console = {
        log: function (...content) {
            console.log('[', new Date().toISOString(), ']: ' + JSON.stringify(content));
        },
        logDev: function (...content) {
            if (config.dev.loglevel > 0) {
                console.log('[', new Date().toISOString(), ']: ' + JSON.stringify(content));
            }
        }
    };

    api.getTranslation = function (key) {
        if (!this.translations?.[key]) {
            this.console.logDev('translation key not found: ' + key);

            return key;
        }

        return this.translations[key];
    };

    api.getSound = function (key) {
        if (!this.sounds?.[key]) {
            this.console.logDev('sound key not found: ' + key);

            return null;
        }

        return this.sounds[key];
    };

    api.overlay = {
        element: null,
        show: (message, type = 'default') => {
            if (api.overlay.element === null) {
                const element = document.createElement('div');
                element.classList.add('overlay');
                document.body.append(element);
                api.overlay.element = element;
            }
            api.overlay.element.classList.remove('overlay--interactive');
            api.overlay.element.innerHTML = message;
            api.overlay.element.dataset.type = type;
        },
        showWaiting: (message) => {
            api.overlay.show(
                '<div><i class="' + config.icons.spinner + '"></i></div><div>' + message + '</div>',
                'progress'
            );
        },
        showInteractiveWaiting: (message, cancelLabel, onCancel) => {
            if (api.overlay.element === null) {
                const element = document.createElement('div');
                element.classList.add('overlay');
                document.body.append(element);
                api.overlay.element = element;
            }
            const el = api.overlay.element;
            el.dataset.type = 'progress';
            el.classList.add('overlay--interactive');

            let messageEl = el.querySelector('[data-overlay-message]');
            let cancelBtn = el.querySelector('[data-overlay-cancel]');
            if (!messageEl || !cancelBtn) {
                el.textContent = '';

                const iconWrap = document.createElement('div');
                const icon = document.createElement('i');
                icon.className = config.icons?.spinner || 'fa fa-spinner fa-spin';
                iconWrap.appendChild(icon);

                messageEl = document.createElement('div');
                messageEl.setAttribute('data-overlay-message', '');

                cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'button rotaryfocus';
                cancelBtn.setAttribute('data-overlay-cancel', '');
                cancelBtn.addEventListener('click', () => {
                    if (typeof el._onCancel === 'function') {
                        el._onCancel();
                    }
                });

                el.append(iconWrap, messageEl, cancelBtn);
            }

            messageEl.textContent = message;
            cancelBtn.textContent = cancelLabel || api.getTranslation('cancel');
            el._onCancel = onCancel;
        },
        showSuccess: (message) => {
            api.overlay.show(message, 'success');
        },
        showWarning: (message) => {
            api.overlay.show(message, 'warning');
        },
        showError: (message) => {
            api.overlay.show(message, 'error');
        },
        close: () => {
            if (api.overlay.element !== null) {
                api.overlay.element.remove();
                api.overlay.element = null;
            }
        }
    };

    api.button = {
        create: (label, iconClass, severity = 'default', prefix = '') => {
            const button = document.createElement('button');
            button.classList.add(prefix + 'button');
            button.classList.add('rotaryfocus');
            button.dataset.severity = severity;

            const iconWrap = document.createElement('span');
            iconWrap.classList.add(prefix + 'button--icon');
            const icon = document.createElement('i');
            icon.classList = iconClass;
            iconWrap.appendChild(icon);
            button.appendChild(iconWrap);

            if (label === '') {
                return button;
            }

            const labelWrap = document.createElement('span');
            labelWrap.classList.add(prefix + 'button--label');
            labelWrap.innerHTML = api.getTranslation(label);
            button.appendChild(labelWrap);

            return button;
        }
    };

    api.modal = {
        element: null,
        open: (type = 'default') => {
            if (api.modal.element === null) {
                const element = document.createElement('div');
                element.dataset.type = type;
                element.classList.add('modal');
                element.classList.add('rotarygroup');

                const inner = document.createElement('div');
                inner.classList.add('modal-inner');
                element.appendChild(inner);

                const body = document.createElement('div');
                body.classList.add('modal-body');
                inner.appendChild(body);

                const buttonbar = document.createElement('div');
                buttonbar.classList.add('modal-buttonbar');
                const closeButton = api.button.create('close', 'fa fa-times', 'secondary', 'modal-');
                closeButton.addEventListener('click', () => api.modal.close());
                buttonbar.appendChild(closeButton);
                inner.appendChild(buttonbar);

                document.body.append(element);
                api.modal.element = element;
            }
        },
        close: () => {
            if (api.modal.element !== null) {
                api.modal.element.remove();
                api.modal.element = null;
            }
        }
    };

    api.confirm = async (confirmationText, confirmLabel = 'confirm', cancelLabel = 'cancel') => {
        return new Promise((resolve) => {
            const element = document.createElement('dialog');
            element.classList.add('dialog');
            element.classList.add('rotarygroup');

            const message = document.createElement('div');
            message.classList.add('dialog-message');
            message.textContent = confirmationText;
            element.appendChild(message);

            const buttonbar = document.createElement('div');
            buttonbar.classList.add('dialog-buttonbar');
            element.appendChild(buttonbar);

            // confirm
            const confirmButton = api.button.create(confirmLabel, 'fa fa-check', 'default', 'dialog-');
            confirmButton.addEventListener('click', () => {
                element.close(true);
                element.remove();
                resolve(true);
            });
            buttonbar.appendChild(confirmButton);

            // cancel
            const cancelButton = api.button.create(cancelLabel, 'fa fa-times', 'secondary', 'dialog-');
            cancelButton.addEventListener('click', () => {
                element.close(false);
                element.remove();
                resolve(false);
            });
            buttonbar.appendChild(cancelButton);

            element.addEventListener('cancel', function () {
                element.close(false);
                element.remove();
                resolve(false);
            });

            document.body.append(element);
            element.showModal();
        });
    };

    // Tells the server that this guest is done, so the next one starts with a new print limit.
    api.endPrintSession = async function () {
        if (!(config.print?.session_limit > 0) && !config.cash?.enabled) {
            return;
        }
        for (let attempt = 0; attempt < 3; attempt++) {
            try {
                await api.ajaxWithCsrf({
                    method: 'POST',
                    url: environment.publicFolders.api + '/printDB.php',
                    timeout: 10000,
                    data: { action: 'endSession' }
                });

                return;
            } catch {
                api.console.log('ERROR: The print session could not be ended.');
            }
        }
    };

    // Tells the server that guests left their strip, so it is not offered to the next ones.
    api.endStrip = async function () {
        if (!api.hasUnfinishedStrip) {
            return;
        }
        for (let attempt = 0; attempt < 2; attempt++) {
            try {
                await api.ajaxWithCsrf({
                    method: 'POST',
                    url: environment.publicFolders.api + '/unfinishedStrip.php',
                    timeout: 5000,
                    data: { action: 'end' }
                });
                api.hasUnfinishedStrip = false;

                return;
            } catch {
                api.console.log('ERROR: The unfinished strip could not be ended.');
            }
        }
    };

    // What the print limits still allow, or null when that is unknown or nothing is limited.
    api.getPrintUsage = async function (staff = false) {
        if (!(config.print.limit > 0) && !(config.print.session_limit > 0) && !config.cash?.enabled) {
            return null;
        }
        try {
            return await $.ajax({
                method: 'GET',
                url: environment.publicFolders.api + '/printDB.php',
                cache: false,
                timeout: 5000,
                data: api.addCsrfToPayload({ action: 'getPrintCount', ...(staff && { staff: 1 }) })
            });
        } catch {
            return null;
        }
    };

    // Asks only while there is a choice. The server explains a limit that is already reached.
    api.chooseCopies = async function ({ staff = false } = {}) {
        // A second tap must not open a second question.
        if (api.isChoosingCopies) {
            return 0;
        }
        api.isChoosingCopies = true;
        try {
            const isPaid = Boolean(config.cash?.enabled) && !staff;
            const limit = isPaid ? config.cash.max_copies : config.print.max_multi;
            const usage = limit > 1 ? await api.getPrintUsage(staff) : null;
            const max = Math.min(limit, usage?.remaining ?? (isPaid ? 1 : Infinity));
            if (max > 1) {
                // Guests get all prints that they paid, unless they choose less.
                return await api.askCopies(max, isPaid ? max : 1);
            }

            return staff ? Number(await api.confirm(api.getTranslation('staff_print_confirm'))) : 1;
        } finally {
            api.isChoosingCopies = false;
        }
    };

    api.askCopies = async (max = config.print.max_multi, copies = 1) => {
        return new Promise((resolve) => {
            const element = document.createElement('dialog');
            element.classList.add('dialog');
            element.classList.add('rotarygroup');

            const message = document.createElement('div');
            message.classList.add('dialog-message');
            message.textContent = api.getTranslation('print:choose_copies');
            element.appendChild(message);

            const inputSection = document.createElement('div');
            inputSection.classList.add('buttonbar--print-copies');
            const minusButton = api.button.create('', 'fa fa-minus', 'default', '');
            const plusButton = api.button.create('', 'fa fa-plus', 'default', '');
            const inputText = document.createElement('input');
            inputText.classList.add('form-input-copies');
            inputText.value = String(copies);
            minusButton.addEventListener('click', () => {
                const oldValue = parseInt(inputText.value, 10);
                inputText.value = String(Math.max(1, oldValue - 1));
            });
            plusButton.addEventListener('click', () => {
                const oldValue = parseInt(inputText.value, 10);
                inputText.value = String(Math.min(max, oldValue + 1));
            });
            inputSection.append(minusButton);
            inputSection.append(inputText);
            inputSection.append(plusButton);
            element.append(inputSection);

            const buttonbar = document.createElement('div');
            buttonbar.classList.add('dialog-buttonbar');
            element.appendChild(buttonbar);

            // confirm
            const confirmButton = api.button.create('print', 'fa fa-check', 'default', 'dialog-');
            confirmButton.addEventListener('click', () => {
                element.close(true);
                element.remove();
                resolve(Math.min(max, Math.max(1, parseInt(inputText.value, 10) || 1)));
            });
            buttonbar.appendChild(confirmButton);

            // cancel
            const cancelButton = api.button.create('cancel', 'fa fa-times', 'secondary', 'dialog-');
            cancelButton.addEventListener('click', () => {
                element.close(false);
                element.remove();
                resolve(false);
            });
            buttonbar.appendChild(cancelButton);

            element.addEventListener('cancel', function () {
                element.close(false);
                element.remove();
                resolve(false);
            });

            document.body.append(element);
            element.showModal();
        });
    };

    api.askPrintUnlockPin = (notice) => api.askPin('print_unlock_pin_prompt', 'reset_lock', notice);

    // Resolves with the PIN, or with null when the dialog is cancelled.
    api.askPin = (prompt, confirmLabel, notice = '') => {
        return new Promise((resolve) => {
            const dialog = document.createElement('dialog');
            dialog.classList.add('dialog', 'rotarygroup', 'print-pin-dialog');
            dialog.setAttribute('aria-labelledby', 'print-unlock-pin-label');

            const form = document.createElement('form');
            form.method = 'dialog';
            form.autocomplete = 'off';
            const field = document.createElement('div');
            field.className = 'dialog-message';
            const label = document.createElement('label');
            label.id = 'print-unlock-pin-label';
            label.htmlFor = 'print-unlock-pin';
            label.textContent = api.getTranslation(prompt);
            const input = document.createElement('input');
            input.id = label.htmlFor;
            input.className = 'form-input';
            input.type = 'password';
            input.inputMode = 'numeric';
            input.autocomplete = 'off';
            input.setAttribute('data-1p-ignore', '');
            input.pattern = '[0-9]{4}';
            input.maxLength = 4;
            input.required = true;
            input.autofocus = true;

            const keypad = document.createElement('div');
            keypad.id = 'print-unlock-keypad';
            const indicators = document.createElement('div');
            indicators.className = 'print-pin-indicators';
            indicators.setAttribute('aria-hidden', 'true');
            for (let i = 0; i < input.maxLength; i++) {
                indicators.append(document.createElement('span'));
            }
            const updateIndicators = () => {
                Array.from(indicators.children).forEach((indicator, i) => {
                    indicator.classList.toggle('filled', i < input.value.length);
                    indicator.classList.toggle('active', i === input.value.length);
                });
            };
            input.addEventListener('input', updateIndicators);
            keypad.addEventListener('click', updateIndicators);
            updateIndicators();
            keypad.append(indicators);
            field.append(label, input, keypad);
            if (notice) {
                const costNotice = document.createElement('p');
                costNotice.id = 'print-unlock-cost-notice';
                costNotice.textContent = notice;
                field.append(costNotice);
                dialog.setAttribute('aria-describedby', costNotice.id);
            }

            const buttonbar = document.createElement('div');
            buttonbar.className = 'dialog-buttonbar';
            const unlock = api.button.create(confirmLabel, 'fa fa-check', 'default', 'dialog-');
            unlock.value = 'unlock';
            const cancel = api.button.create('cancel', 'fa fa-times', 'secondary', 'dialog-');
            cancel.formNoValidate = true;
            buttonbar.append(unlock, cancel);
            form.append(field, buttonbar);
            dialog.append(form);

            const viewport = window.visualViewport;
            const keyboard = navigator.virtualKeyboard;
            const startHeight = viewport?.height;
            const startWidth = viewport?.width;
            const startScale = viewport?.scale;
            const listeners = new AbortController();
            const updateKeypad = () => {
                const viewportShrank =
                    navigator.maxTouchPoints > 0 &&
                    viewport &&
                    viewport.width === startWidth &&
                    viewport.scale === startScale &&
                    startHeight - viewport.height >= 100;
                const nativeKeyboardVisible = keyboard?.boundingRect.height > 0 || viewportShrank;
                keypad.hidden = nativeKeyboardVisible;
                dialog.classList.toggle('print-pin-dialog--keypad', !keypad.hidden);
            };
            viewport?.addEventListener('resize', updateKeypad, { signal: listeners.signal });
            keyboard?.addEventListener('geometrychange', updateKeypad, { signal: listeners.signal });
            dialog.addEventListener('close', () => {
                listeners.abort();
                const pin = dialog.returnValue === 'unlock' ? input.value : null;
                dialog.remove();
                resolve(pin);
            });
            document.body.append(dialog);
            virtualKeyboard.initialize('numeric', '#print-unlock-pin', '#print-unlock-keypad');
            keypad.querySelectorAll('button').forEach((button) => button.classList.add('rotaryfocus'));
            const backspace = keypad.querySelector('.backspace');
            const chevron = document.createElement('i');
            chevron.className = 'fa fa-chevron-left';
            chevron.setAttribute('aria-hidden', 'true');
            backspace.replaceChildren(chevron);
            backspace.setAttribute('aria-label', api.getTranslation('delete'));
            dialog.showModal();
            updateKeypad();
        });
    };

    // Asset addresses change with their content, so only a manual reload has to download everything again.
    api.reloadPage = function (refreshAssets = false, options = {}) {
        const url = new URL(window.location.href);
        // With a hash the browser would only scroll instead of loading the page.
        url.hash = '';
        if (refreshAssets) {
            url.searchParams.set('refresh', '1');
        }
        api.navigate(url.toString(), options);
    };

    api.getRequest = function (url) {
        api.console.log('Sending GET request to: ' + url);
        fetch(new Request(addCsrfToUrl(url)), {
            method: 'GET',
            mode: 'cors',
            credentials: 'same-origin'
        })
            .then(function (response) {
                if (response.status === 200) {
                    return response.text();
                } else if (response.status === 403) {
                    return response.text().then((bodyText) => {
                        throw new Error(bodyText || 'Forbidden');
                    });
                } else if (response.status === 404) {
                    throw new Error('No records found');
                } else {
                    throw new Error('Unhandled request status: ' + response.status);
                }
            })
            .then(function (data) {
                api.console.log(data);
            })
            .catch(function (error) {
                if (api.isCsrfErrorText(error.message)) {
                    api.handleCsrfMismatch(url);
                    return;
                }
                api.console.log('Error occurred: ' + error.message);
            });
    };

    api.isVideoFile = function (filename) {
        const extension = api.getFileExtension(filename);

        return extension === 'mp4' || extension === 'gif';
    };

    api.getFileExtension = function (filename) {
        const parts = filename.split('.');

        return parts[parts.length - 1];
    };

    let galleryPrintCountRevision = 0;
    let pendingGalleryPrintCountRevision = null;

    function renderGalleryPrintCount(counter, count, locked) {
        counter.find('.gallery-print-count-value').text(count ?? '—');
        counter
            .add('.pswp__button--print')
            .toggleClass('error', locked === true)
            .toggleClass('warning', locked === null);
    }

    api.refreshGalleryPrintCount = function () {
        const counter = $('#gallery-print-count');
        if (!counter.length || pendingGalleryPrintCountRevision === galleryPrintCountRevision) {
            return;
        }

        const revision = ++galleryPrintCountRevision;
        pendingGalleryPrintCountRevision = revision;
        $.ajax({
            method: 'GET',
            url: environment.publicFolders.api + '/printDB.php',
            cache: false,
            data: api.addCsrfToPayload({ action: 'getPrintCount' }),
            success: (data) => {
                if (revision === galleryPrintCountRevision) {
                    renderGalleryPrintCount(counter, data.count, data.locked);
                }
            },
            error: () => {
                if (revision === galleryPrintCountRevision) {
                    renderGalleryPrintCount(counter, null, null);
                }
            },
            complete: () => {
                if (pendingGalleryPrintCountRevision === revision) {
                    pendingGalleryPrintCountRevision = null;
                }
            }
        });
    };

    /*
     * Many drivers have paper that is a bit larger than 4x6 inch, because they cut off the edge. A sheet of exactly 4x6
     * inch would leave a white border there, so it fills the page. The height of a page is only known as 100%: with vh
     * one row can stay white. "4x6" is how the booth printed up to 1.3.0.
     */
    const getPageStyle = (size) =>
        size === '4x6'
            ? `@page { size: 4in 6in; margin: 0; }
                html, body { margin: 0; }
                img { display: block; width: 4in; height: 6in; }
                img + img { break-before: page; }`
            : `@page { size: portrait; margin: 0; }
                html, body { margin: 0; height: 100%; }
                img { display: block; width: 100%; height: 100%; }
                img + img { break-before: page; }`;

    // Prints a finished sheet. With --kiosk-printing the browser skips its print dialog.
    api.printSheet = async function (sheet, print = (page) => page.print()) {
        document.querySelector('.print-sheet')?.remove();
        const frame = document.createElement('iframe');
        frame.className = 'print-sheet';
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        // A frame with display: none would print an empty page.
        frame.style.cssText = 'position: fixed; width: 0; height: 0; border: 0; visibility: hidden;';
        const loaded = new Promise((resolve) => frame.addEventListener('load', resolve, { once: true }));
        frame.srcdoc = `<!doctype html>
            <style>
                ${getPageStyle(sheet.pageSize ?? (typeof config === 'undefined' ? '' : config.print?.page_size))}
            </style>
            ${'<img alt="">'.repeat(sheet.copies)}`;
        document.body.append(frame);
        await loaded;

        const pictures = [...frame.contentDocument.images];
        await Promise.all(
            pictures.map((picture) => {
                picture.src = new URL(sheet.url, document.baseURI).href;

                return picture.decode();
            })
        );
        frame.contentWindow.focus();
        print(frame.contentWindow);
        window.focus();
    };

    // The browser could not hand the sheet to the printer, so it must not count.
    const undoPrint = async function (id) {
        try {
            await api.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/printDB.php',
                timeout: 5000,
                data: { action: 'printFailed', id }
            });
        } catch {
            api.console.log('ERROR: The failed print could not be taken back.');
        }
    };

    const getPrintError = function (data) {
        if (data.locked) {
            return data.error;
        }
        if (['session_limit', 'event_limit'].includes(data.reason)) {
            return data.remaining > 0
                ? api.getTranslation('print_copies_left') + ' ' + data.remaining
                : api.getTranslation('print_session_limit');
        }

        return api.getTranslation('print_failed');
    };

    /*
     * Prints once and never tries again. "staff" does not count for the guest. "quiet" only
     * shows errors. The promise ends once the page was handed to the printer or the print failed.
     */
    api.printImage = function (imageSrc, copies, cb, { staff = false, quiet = false } = {}) {
        if (api.isVideoFile(imageSrc)) {
            api.console.log('ERROR: An error occurred: attempt to print non printable file.');
            api.overlay.showError(api.getTranslation('no_printing'));
            setTimeout(() => api.overlay.close(), notificationTimeout);

            return Promise.resolve();
        }
        if (api.isPrinting) {
            api.console.log('Printing in progress: ' + api.isPrinting);

            return Promise.resolve();
        }

        api.isPrinting = true;
        if (!quiet) {
            api.overlay.show(api.getTranslation('printing'));
        }
        if (typeof remoteBuzzerClient !== 'undefined') {
            remoteBuzzerClient.inProgress('print');
        }
        let isShown = !quiet;
        const showMessage = (type, message) => {
            isShown = true;
            api.overlay[type](message);
        };
        const finish = (ms) =>
            setTimeout(() => {
                if (isShown) {
                    api.overlay.close();
                }
                cb();
                api.isPrinting = false;
            }, ms);

        const print = async () => {
            let data;
            try {
                data = await $.ajax({
                    method: 'GET',
                    url: environment.publicFolders.api + '/print.php',
                    data: {
                        filename: imageSrc,
                        copies: copies,
                        ...(staff && { staff: 1 }),
                        [csrf.key]: csrf.token
                    }
                });
            } catch (jqXHR) {
                api.console.log('ERROR: Print failed: ', jqXHR.statusText);
                showMessage('showError', api.getTranslation('print_failed'));
                finish(config.print.time);

                return;
            }
            api.console.log('Picture processed: ', data);

            if (data.sheet) {
                try {
                    await api.printSheet(data.sheet);
                } catch (error) {
                    api.console.log('ERROR: Could not print in the browser: ', String(error));
                    showMessage('showError', api.getTranslation('print_failed'));
                    finish(config.print.time);
                    await undoPrint(data.sheet.id);

                    return;
                }
            }

            const counter = $('#gallery-print-count');
            const locked = data.status === 'locking' || data.locked === true;
            if (counter.length && (data.status === 'ok' || locked)) {
                galleryPrintCountRevision++;
                renderGalleryPrintCount(counter, data.count, locked);
            }
            if (!staff) {
                document.dispatchEvent(new CustomEvent('photobooth:print', { detail: data }));
            }

            if (data.status === 'locking') {
                $('.print-unlock-button').removeClass('hidden');
                if (!quiet) {
                    showMessage(
                        'showWarning',
                        config.print.locking_msg + ' (' + api.getTranslation('printed') + ' ' + data.count + ')'
                    );
                }
                finish(config.print.time);
            } else if (data.status === 'queued') {
                if (!quiet) {
                    showMessage('showWarning', api.getTranslation('print_queued'));
                }
                finish(2000);
            } else if (data.status === 'ok') {
                finish(config.print.time);
            } else {
                api.console.log('ERROR: An error occurred: ', data.error);
                showMessage('showError', getPrintError(data));
                finish(config.print.time);
            }
        };
        api.printJob = print();

        return api.printJob;
    };

    // Enter and Escape can close a dialog before their keyup reaches the page shortcuts.
    const keysPressedInDialog = new Set();
    document.addEventListener(
        'keydown',
        (event) => {
            const key = event.code || event.key;
            if (document.querySelector('dialog[open]')) {
                keysPressedInDialog.add(key);
            } else if (!event.repeat) {
                keysPressedInDialog.delete(key);
            }
        },
        true
    );
    document.addEventListener(
        'keyup',
        (event) => {
            if (keysPressedInDialog.delete(event.code || event.key) || document.querySelector('dialog[open]')) {
                event.stopImmediatePropagation();
            }
        },
        true
    );

    // Link buttons, such as "back" and "close"
    $(document).on('click', 'a.button[href]', function (event) {
        if (!event.isDefaultPrevented() && !this.target && !this.hasAttribute('download')) {
            event.preventDefault();
            api.navigate(this.href);
        }
    });

    $(document).on('keyup', function (ev) {
        if (config.reload.key && parseInt(config.reload.key, 10) === ev.keyCode) {
            api.reloadPage(true);
        }
    });

    return api;
})();

// Init on domready
$(function () {
    photoboothTools.ready = photoboothTools.initialize().then(() => {
        photoboothTools.console.log('PhotoboothTools: initialized');
        photoboothTools.console.log('Loglevel: ' + config.dev.loglevel);
    });
});
