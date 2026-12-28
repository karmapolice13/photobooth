/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The setup page of the QR download with mobile data (admin/download). api/downloadStorage.php checks and
 * keeps everything. The keys only go to the server and never come back.
 */
$(function () {
    const root = document.getElementById('qr-setup');
    const form = document.getElementById('qr-form');
    if (!root || !form) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/downloadStorage.php';
    const REFRESH_MS = 15000;
    // The order in which the booth does the test
    const STEPS = ['upload', 'open', 'download', 'clock', 'delete'];
    const FIELD_OF_REASON = { account: 'account', bucket: 'bucket', key: 'key_id', days: 'days' };

    const byId = (id) => document.getElementById('qr-' + id);
    const field = (name) => form.elements.namedItem(name);
    const has = (key) => 'qr_download:' + key in settings.texts;
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['qr_download:' + key] ?? key
        );
    const explain = (reason) => text(has('reason_' + reason) ? 'reason_' + reason : 'reason_booth');
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const formatBytes = (bytes) =>
        bytes < 1e9
            ? Math.ceil(bytes / 1e6).toLocaleString() + ' MB'
            : (bytes / 1e9).toLocaleString([], { maximumFractionDigits: 1 }) + ' GB';
    const formatTime = (seconds) =>
        new Date(seconds * 1000).toLocaleString([], {
            month: 'long',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit'
        });

    let storage = null;
    let isBusy = false;

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '') {
            super(message);
            this.reason = reason;
        }
    }

    const request = async (fields = null, isRepeated = false) => {
        let response;
        let answer;
        try {
            response = await fetch(API, {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                // The test waits for the storage several times.
                signal: AbortSignal.timeout(fields?.action === 'test' ? 180000 : 30000)
            });
            answer = await response.json().catch(() => null);
        } catch (error) {
            throw new RequestError('booth_offline', String(error));
        }
        if (response.ok && answer?.storage) {
            return answer;
        }
        // The login may have changed the token. Nothing was done yet, so it is safe to send it again.
        if (answer?.reason === 'csrf' && !isRepeated && (await photoboothTools.refreshCsrfToken())) {
            return request(fields, true);
        }
        // "server" of the storage only comes as the result of a test.
        const reason = answer?.reason === 'server' ? 'booth' : answer?.reason;
        throw new RequestError(reason ?? 'booth', answer?.error ?? 'HTTP ' + response.status);
    };

    // ---------------------------------------------------------------- questions and errors

    const dialog = byId('dialog');

    /**
     * @returns {Promise<string>} Value of the button, or "" after Escape
     */
    const ask = (title, content, buttons) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'qr-dialog-title';
            const bar = create('div', 'qr-dialog__buttons');
            bar.append(
                ...buttons.map(([value, label, look]) => {
                    const button = create('button', 'qr-button' + (look ? ' qr-button--' + look : ''), label);
                    button.type = 'button';
                    button.addEventListener('click', () => dialog.close(value));

                    return button;
                })
            );
            dialog.replaceChildren(
                heading,
                ...content.map((item) => (typeof item === 'string' ? create('p', '', item) : item)),
                bar
            );
            dialog.returnValue = '';
            dialog.addEventListener('close', () => resolve(dialog.returnValue), { once: true });
            dialog.showModal();
            // The safe answer
            bar.firstElementChild.focus();
        });

    const markField = (name, message = '') => {
        ['account', 'bucket', 'key_id', 'secret', 'days'].forEach((other) => {
            field(other).removeAttribute('aria-invalid');
            form.querySelector('#qr-' + other + '-error')?.remove();
            field(other).setAttribute('aria-describedby', 'qr-' + other + '-help');
        });
        if (!name) {
            return;
        }
        const error = create('p', 'qr-field__error', message);
        error.id = 'qr-' + name + '-error';
        field(name).setAttribute('aria-invalid', 'true');
        field(name).setAttribute('aria-describedby', error.id + ' qr-' + name + '-help');
        field(name).after(error);
        field(name).focus();
    };

    const showError = async (error) => {
        photoboothTools.console.log('ERROR: QR download: ' + error.reason, error.message);
        const name = FIELD_OF_REASON[error.reason];
        if (name) {
            // The server says which of both keys has the wrong form, for the log only.
            markField(error.message.includes('secret') ? 'secret' : name, explain(error.reason));

            return;
        }
        if (['login', 'login_off', 'csrf'].includes(error.reason)) {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await ask(text('login_title'), [text('login_text'), link], [['', text('close'), 'plain']]);

            return;
        }
        await ask(text('error_title'), [explain(error.reason)], [['', text('close'), 'plain']]);
    };

    /** Runs a job that waits for the server. */
    const run = async (button, job) => {
        if (isBusy) {
            return false;
        }
        isBusy = true;
        root.classList.add('is-busy');
        button.setAttribute('aria-busy', 'true');
        try {
            await job();

            return true;
        } catch (error) {
            isBusy = false;
            await showError(error instanceof RequestError ? error : new RequestError('booth', String(error)));

            return false;
        } finally {
            isBusy = false;
            root.classList.remove('is-busy');
            button.removeAttribute('aria-busy');
        }
    };

    // ---------------------------------------------------------------- state

    const isComplete = () => storage.account !== '' && storage.bucket !== '' && storage.key_stored;

    const getState = () => {
        if (!isComplete()) {
            return 'empty';
        }
        if (storage.tested_at === null) {
            return 'untested';
        }
        if (!storage.enabled) {
            return 'off';
        }

        // The clock of the computer went back behind the last test.
        return storage.ready ? 'on' : 'clock';
    };

    const showMonth = ({ name, bytes, free_bytes: freeBytes, warning, dropped }) => {
        const month = new Date(name + '-15T12:00:00').toLocaleDateString([], { month: 'long' });
        byId('month-title').textContent = text('month', month);
        const label = text('month_amount', formatBytes(bytes), formatBytes(freeBytes));
        const meter = create('div', 'qr-meter' + (warning ? ' qr-meter--warning' : ''));
        const bar = create('span');
        bar.style.width = Math.min(100, (bytes / freeBytes) * 100) + '%';
        meter.append(bar);
        meter.setAttribute('aria-hidden', 'true');
        byId('month').replaceChildren(
            label,
            meter,
            create('small', '', text(warning ? 'month_warning' : 'month_help'))
        );
        if (dropped > 0) {
            byId('month').append(create('small', 'qr-warning', text('dropped', dropped)));
        }
    };

    const showRule = ({ state, days }) => {
        const isGood = state === 'ok';
        let key = 'rule_' + state;
        if (storage.tested_at === null && state === 'unknown') {
            key = 'rule_untested';
        }
        const values = state === 'short' || state === 'long' ? [days, storage.days, storage.days] : [storage.days];
        const icon = create('i', 'fa ' + (isGood ? 'fa-circle-check' : 'fa-circle-info'));
        if (['missing', 'short'].includes(state)) {
            icon.className = 'fa fa-triangle-exclamation';
        }
        byId('rule').replaceChildren(icon, ' ' + text(key, ...values));
    };

    const showOnline = ({ count, next }) => {
        let content = text('online_none');
        if (count > 0) {
            content = text('online_some', count) + ' ';
            // The booth looks every few minutes while it is open.
            content += next * 1000 > Date.now() ? text('online_next', formatTime(next)) : text('online_due');
        }
        byId('online').textContent = content;
    };

    const show = ({ storage: newStorage }, isForm = true) => {
        storage = newStorage;
        const state = getState();
        const status = byId('status');
        status.dataset.state = state;
        const icon = { on: 'fa-check', off: 'fa-pause', clock: 'fa-triangle-exclamation' }[state] ?? 'fa-circle-info';
        status.querySelector('.qr-status__icon i').className = 'fa ' + icon;
        const setText = (element, content) => {
            // Screen readers read only real changes.
            if (element.textContent !== content) {
                element.textContent = content;
            }
        };
        setText(byId('status-title'), text('state_' + state));
        setText(
            byId('status-text'),
            text('state_' + state + '_text', storage.days) +
                (storage.tested_at ? ' ' + text('tested_at', formatTime(storage.tested_at)) : '')
        );

        const toggle = byId('enabled');
        const isOn = state === 'on' || state === 'clock';
        toggle.disabled = !['on', 'off', 'clock'].includes(state);
        toggle.setAttribute('aria-checked', String(isOn));
        toggle.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');

        const gif = byId('gif');
        byId('gif-option').hidden = !isComplete();
        gif.setAttribute('aria-checked', String(storage.gif));
        gif.querySelector('.qr-switch__value').textContent = text(storage.gif ? 'on' : 'off');

        const error = byId('error');
        error.hidden = !storage.error || !isComplete();
        error.textContent = storage.error
            ? text('last_error', formatTime(storage.error.at)) + ' ' + explain(storage.error.reason)
            : '';
        byId('facts').hidden = !isComplete();
        byId('pending').textContent =
            storage.pending === 0 ? text('pending_none') : text('pending_some', storage.pending);
        showOnline(storage.online);
        showRule(storage.rule);
        showMonth(storage.month);

        byId('forget').hidden = !storage.key_stored;
        byId('key-note').querySelector('span').textContent = text(storage.key_stored ? 'keys_stored' : 'keys_new');
        form.querySelectorAll('[data-key]').forEach((input) => {
            input.placeholder = storage.key_stored ? text('key_placeholder') : '';
        });
        if (isForm) {
            ['account', 'bucket', 'days'].forEach((name) => {
                field(name).value = storage[name];
            });
            form.querySelectorAll('[data-key]').forEach((input) => {
                input.value = '';
            });
            markField(null);
        }
    };

    const isChanged = () =>
        ['account', 'bucket', 'days'].some((name) => field(name).value.trim() !== String(storage[name])) ||
        [...form.querySelectorAll('[data-key]')].some((input) => input.value.trim() !== '');

    // ---------------------------------------------------------------- buttons

    const save = async () => {
        const empty = ['account', 'bucket', ...(storage.key_stored ? [] : ['key_id', 'secret'])].find(
            (name) => field(name).value.trim() === ''
        );
        if (empty) {
            markField(empty, text('field_empty'));

            return false;
        }
        const isOther = ['account', 'bucket'].some((name) => field(name).value.trim() !== storage[name]);
        if (storage.pending > 0 && isOther) {
            const answer = await ask(
                text('other_bucket_title'),
                [text('other_bucket_text', storage.pending)],
                [
                    ['', text('cancel'), 'plain'],
                    ['save', text('save'), '']
                ]
            );
            if (answer !== 'save') {
                return false;
            }
        }
        const values = Object.fromEntries(new FormData(form));

        return run(byId('save'), async () => {
            show(await request({ action: 'save', ...values }));
            byId('test-result').hidden = true;
        });
    };

    const showTest = ({ success, step, reason, clock_offset: offset }) => {
        const result = byId('test-result');
        const list = create('ul');
        const failed = STEPS.indexOf(step);
        STEPS.forEach((name, index) => {
            const state = success || index < failed ? 'done' : index === failed ? 'failed' : 'open';
            const item = create('li', 'qr-test__' + state);
            const icon = { done: 'fa-circle-check', failed: 'fa-circle-xmark', open: 'fa-circle-minus' }[state];
            item.append(create('i', 'fa ' + icon), ' ' + text('step_' + name) + ' ');
            item.append(
                create('span', 'qr-hidden', '(' + text(state === 'open' ? 'step_open_state' : 'step_' + state) + ')')
            );
            list.append(item);
        });
        const minutes = Math.round(Math.abs(offset ?? 0) / 60);
        result.className = 'qr-test' + (success ? ' qr-test--success' : ' qr-test--failed');
        result.replaceChildren(create('h3', '', text(success ? 'test_success' : 'test_failed')), list);
        if (success) {
            result.append(create('p', '', text('test_success_text')));
        } else {
            result.append(create('p', '', explain(reason)));
            if (reason === 'clock' && minutes > 0) {
                result.append(create('p', '', text(offset > 0 ? 'clock_fast' : 'clock_slow', minutes)));
            }
        }
        result.hidden = false;
        result.scrollIntoView({ block: 'nearest' });
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (storage && (await save())) {
            openToast(text('saved'), 'isSuccess', 4000);
            byId('test').focus();
        }
    });

    byId('test').addEventListener('click', async (event) => {
        if (!storage || isBusy) {
            return;
        }
        // The test uses the stored values, so they have to be the ones on the screen.
        if ((isChanged() || !isComplete()) && !(await save())) {
            return;
        }
        const button = event.currentTarget ?? byId('test');
        const result = byId('test-result');
        result.className = 'qr-test';
        result.replaceChildren(create('h3', '', text('test_running')));
        result.hidden = false;
        const isDone = await run(button, async () => {
            const answer = await request({ action: 'test' });
            show(answer);
            showTest(answer.test);
        });
        result.hidden = !isDone;
    });

    byId('enabled').addEventListener('click', (event) => {
        const enabled = event.currentTarget.getAttribute('aria-checked') === 'true' ? '0' : '1';
        run(event.currentTarget, async () => {
            show(await request({ action: 'enable', enabled }), false);
            openToast(text(enabled === '1' ? 'turned_on' : 'turned_off'), 'isSuccess', 3000);
        });
    });

    byId('gif').addEventListener('click', (event) => {
        const enabled = event.currentTarget.getAttribute('aria-checked') === 'true' ? '0' : '1';
        run(event.currentTarget, async () => {
            show(await request({ action: 'gif', enabled }), false);
            openToast(text(enabled === '1' ? 'gif_turned_on' : 'gif_turned_off'), 'isSuccess', 3000);
        });
    });

    byId('forget').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        const answer = await ask(
            text('forget_title'),
            [
                text('forget_text'),
                ...(storage.pending > 0 ? [text('forget_pending', storage.pending)] : []),
                text('forget_online')
            ],
            [
                ['', text('cancel'), 'plain'],
                ['forget', text('forget'), 'danger']
            ]
        );
        if (answer !== 'forget') {
            return;
        }
        const isDone = await run(button, async () => {
            show(await request({ action: 'forget' }));
            byId('test-result').hidden = true;
            byId('guide').open = true;
        });
        if (isDone) {
            openToast(text('forgotten'), 'isSuccess', 4000);
            field('account').focus();
        }
    });

    window.addEventListener('beforeunload', (event) => {
        if (storage && isChanged()) {
            event.preventDefault();
        }
    });

    // ---------------------------------------------------------------- start

    const start = async () => {
        try {
            show(await request());
            // The guide is only in the way once it has done its job.
            byId('guide').open = !['on', 'off'].includes(getState());
        } catch (error) {
            byId('status-title').textContent = text('error_title');
            await showError(error instanceof RequestError ? error : new RequestError('booth', String(error)));
        }
    };
    start();

    // Waiting uploads and problems change while the booth is used.
    setInterval(async () => {
        if (!storage || isBusy || document.hidden || dialog.open) {
            return;
        }
        try {
            const answer = await request();
            if (!isBusy) {
                show(answer, false);
            }
        } catch (error) {
            photoboothTools.console.log('QR download: no new state', error.message);
        }
    }, REFRESH_MS);
});
