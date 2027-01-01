/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The page Cash Payment (admin/cash): prices, the money in the box, and test money that works like a machine.
 * The server counts, see api/cashBox.php.
 */
$(function () {
    const root = document.getElementById('cash');
    const form = document.getElementById('cash-form');
    if (!root || !form) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/cashBox.php';
    const REFRESH_MS = 3000;
    const DAYS = 31;
    const FIELDS = ['price', 'extra_price', 'max_prints'];
    const REFUSALS = ['off', 'disk', 'locked', 'paper', 'busy', 'camera', 'enough'];

    const byId = (id) => document.getElementById('cash-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['cash:' + key] ?? key
        );
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const format = (pesos) => '₱' + Number(pesos).toLocaleString('en-US');
    const formatTime = (seconds) =>
        new Date(seconds * 1000).toLocaleString([], {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: settings.timeZone
        });
    const formatDay = (day) =>
        new Date(day + 'T12:00:00').toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });
    const setText = (element, content) => {
        // Screen readers read only real changes.
        if (element.textContent !== content) {
            element.textContent = content;
        }
    };

    const dialog = byId('dialog');
    let state = null;
    let isBusy = false;

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '', detail = '') {
            super(message);
            this.reason = reason;
            this.detail = detail;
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
                signal: AbortSignal.timeout(20000)
            });
            answer = await response.json().catch(() => null);
        } catch (error) {
            throw new RequestError('offline', String(error));
        }
        if (response.ok && answer) {
            return answer;
        }
        // The login may have changed the token. Nothing was done yet, so it is safe to send it again.
        if (answer?.reason === 'csrf' && !isRepeated && (await photoboothTools.refreshCsrfToken())) {
            return request(fields, true);
        }
        throw new RequestError(
            answer?.reason ?? 'server',
            answer?.error ?? 'HTTP ' + response.status,
            answer?.detail ?? ''
        );
    };

    /** Resolves with true after a tap on the first button. Without its label, there is only "Close". */
    const openDialog = (title, content, label = null) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'cash-dialog-title';
            const bar = create('div', 'qr-dialog__buttons');
            const add = (className, caption, value) => {
                const button = create('button', className, caption);
                button.type = 'button';
                button.addEventListener('click', () => dialog.close(value));
                bar.append(button);

                return button;
            };
            dialog.returnValue = '';
            if (label) {
                add('qr-button', label, 'yes');
            }
            const close = add('qr-button qr-button--plain', text(label ? 'cancel' : 'close'), '');
            dialog.replaceChildren(heading, ...content, bar);
            dialog.addEventListener('close', () => resolve(dialog.returnValue === 'yes'), { once: true });
            dialog.showModal();
            close.focus();
        });

    const markField = (name, isWrong) => {
        byId(name + '-error').hidden = !isWrong;
        byId(name).toggleAttribute('aria-invalid', isWrong);
    };

    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Cash payment: ' + reason, error.message);
        if (['login', 'login_off', 'csrf'].includes(reason)) {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await openDialog(text('login_title'), [create('p', '', text('login_text')), link]);
        } else if (FIELDS.includes(reason)) {
            markField(reason, true);
            byId(reason).focus();
        } else if (reason === 'refused') {
            openToast(text('refused_' + (REFUSALS.includes(error.detail) ? error.detail : 'other')), 'isError', 6000);
        } else {
            const known = ['offline', 'changed'].includes(reason) ? reason : 'server';
            await openDialog(text('error_title'), [create('p', '', text('error_' + known))]);
        }
    };

    /** Runs a job that waits for the server, one at a time. */
    const run = async (button, job) => {
        if (isBusy || !state) {
            return;
        }
        isBusy = true;
        root.classList.add('is-busy');
        button.setAttribute('aria-busy', 'true');
        try {
            await job();
        } catch (error) {
            await showError(error);
        } finally {
            isBusy = false;
            root.classList.remove('is-busy');
            button.removeAttribute('aria-busy');
        }
    };

    // ---------------------------------------------------------------- state

    const showDays = (days) => {
        byId('none').hidden = days.length > 0;
        byId('days').hidden = days.length === 0;
        const list = (pieces) =>
            Object.entries(pieces)
                .map(([value, number]) => [Number(value), number])
                .sort(([a], [b]) => b - a)
                .map(([value, number]) => number + ' × ' + format(value))
                .join(', ');
        const rows = days.slice(0, DAYS).map(({ day, amount, bills, coins, visits, given, test }) => {
            const row = create('tr');
            const head = create('th', '', formatDay(day));
            head.scope = 'row';
            const pieces = [
                ['bills', list(bills)],
                ['coins', list(coins)]
            ]
                .filter(([, content]) => content !== '')
                .map(([kind, content]) => text('pieces_' + kind, content))
                .join(' · ');
            row.append(
                head,
                ...[format(amount), pieces || '–', visits, given ? format(given) : '–', test ? format(test) : '–'].map(
                    (content) => create('td', '', String(content))
                )
            );

            return row;
        });
        byId('days')
            .querySelector('tbody')
            .replaceChildren(...rows);
    };

    const show = (answer, isForm = true) => {
        state = answer;
        const { settings: shop, report, cash } = answer;
        const isFree = shop.enabled && cash.refused === 'off';
        const look = isFree ? 'asks' : shop.enabled ? 'on' : 'off';
        byId('status').dataset.state = look;
        byId('status').querySelector('.qr-status__icon i').className =
            'fa ' + { on: 'fa-check', off: 'fa-pause', asks: 'fa-calendar-days' }[look];
        const title = isFree ? 'free' : look;
        setText(byId('status-title'), text('state_' + title));
        setText(byId('status-text'), text('state_' + title + '_text', format(shop.price)));
        const toggle = byId('enabled');
        toggle.disabled = false;
        toggle.setAttribute('aria-checked', String(shop.enabled));
        toggle.querySelector('.qr-switch__value').textContent = text(shop.enabled ? 'on' : 'off');
        if (isForm) {
            FIELDS.forEach((name) => {
                byId(name).value = shop[name];
                byId(name).disabled = false;
                markField(name, false);
            });
        }

        setText(byId('box'), format(report.box.amount));
        setText(byId('box-since'), report.box.since ? text('box_since', formatTime(report.box.since)) : '');
        byId('empty').disabled = report.box.amount === 0;
        showDays(report.days);
        byId('emptied').hidden = report.emptied.length === 0;
        byId('emptied')
            .querySelector('ul')
            .replaceChildren(
                ...report.emptied
                    .slice(0, 10)
                    .map(({ at, amount }) => create('li', '', formatTime(at) + ': ' + format(amount)))
            );

        const isClosed = !['page', null].includes(cash.refused);
        setText(
            byId('credit'),
            text(cash.visit ? 'credit_visit' : 'credit', format(cash.credit)) +
                (isClosed ? ' ' + text('refused_' + (REFUSALS.includes(cash.refused) ? cash.refused : 'other')) : '')
        );
        byId('clear').hidden = report.credit === 0;
    };

    // ---------------------------------------------------------------- buttons

    const save = async (isEnabled) => {
        const wrong = FIELDS.filter((name) => {
            const field = byId(name);
            const number = /^\d{1,6}$/.test(field.value.trim()) ? Number(field.value) : -1;
            const isWrong = number < Number(field.dataset.min) || number > Number(field.dataset.max);
            markField(name, isWrong);

            return isWrong;
        });
        if (wrong.length > 0) {
            byId(wrong[0]).focus();

            return;
        }
        const values = Object.fromEntries(FIELDS.map((name) => [name, String(Number(byId(name).value))]));
        show(await request({ action: 'save', enabled: isEnabled ? '1' : '0', ...values }));
        openToast(text('saved'), 'isSuccess', 4000);
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        run(byId('save'), () => save(state.settings.enabled));
    });

    byId('enabled').addEventListener('click', (event) =>
        run(event.currentTarget, async () => {
            const isOn = state.settings.enabled;
            if (isOn || (await openDialog(text('on_title'), [create('p', '', text('on_text'))], text('on_yes')))) {
                await save(!isOn);
            }
        })
    );

    byId('empty').addEventListener('click', (event) =>
        run(event.currentTarget, async () => {
            const { amount } = state.report.box;
            const question = [create('p', '', text('empty_text', format(amount)))];
            if (await openDialog(text('empty_title'), question, text('empty_yes'))) {
                show(await request({ action: 'empty', amount }), false);
                openToast(text('empty_done'), 'isSuccess', 4000);
            }
        })
    );

    root.querySelectorAll('[data-test]').forEach((button) =>
        button.addEventListener('click', () =>
            run(button, async () => {
                const id = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
                show(await request({ action: 'test', amount: button.dataset.test, id }), false);
            })
        )
    );

    byId('clear').addEventListener('click', (event) =>
        run(event.currentTarget, async () => {
            const question = [create('p', '', text('clear_text', format(state.report.credit)))];
            if (await openDialog(text('clear_title'), question, text('clear'))) {
                show(await request({ action: 'clear' }), false);
            }
        })
    );

    // ---------------------------------------------------------------- start

    const start = async () => {
        try {
            show(await request());
        } catch (error) {
            byId('status-title').textContent = text('error_title');
            await showError(error);
        }
    };
    start();

    // Guests pay while this page is open.
    setInterval(async () => {
        if (!state || isBusy || document.hidden || dialog.open) {
            return;
        }
        try {
            const answer = await request();
            if (!isBusy) {
                show(answer, false);
            }
        } catch (error) {
            photoboothTools.console.log('Cash payment: no new state', error.message);
        }
    }, REFRESH_MS);
});
