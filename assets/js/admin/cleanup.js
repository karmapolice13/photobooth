/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The page of the photo cleanup (admin/cleanup). api/cleanup.php counts and deletes. It refuses to delete more
 * photos than the owner has seen in the question of this page.
 */
$(function () {
    const root = document.getElementById('cleanup');
    const form = document.getElementById('cleanup-form');
    if (!root || !form) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/cleanup.php';
    const REFRESH_MS = 60000;
    // Between two requests of "Delete now", if a guest is at the booth or a file is in use
    const BUSY_MS = 5000;

    const byId = (id) => document.getElementById('cleanup-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['cleanup:' + key] ?? key
        );
    /** For example "1 photo" or "1,200 photos" */
    const amount = (key, number) => text(key + (number === 1 ? '_one' : '_some'), number.toLocaleString());
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const formatDay = (seconds) =>
        new Date(seconds * 1000).toLocaleDateString([], {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            timeZone: settings.timeZone
        });
    const formatTime = (seconds) =>
        new Date(seconds * 1000).toLocaleString([], {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: settings.timeZone
        });

    const dialog = byId('dialog');
    const field = byId('days');
    let status = null;
    let isBusy = false;
    let isStopped = false;

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '') {
            super(message);
            this.reason = reason;
        }
    }

    const request = async (query = null, fields = null, isRepeated = false) => {
        let response;
        let answer;
        try {
            response = await fetch(API + (query ? '?' + new URLSearchParams(query) : ''), {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(60000)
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
            return request(query, fields, true);
        }
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status);
    };

    // ---------------------------------------------------------------- questions and errors

    const ask = (title, content, buttons) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'cleanup-dialog-title';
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

    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Photo cleanup: ' + reason, error.message);
        if (['login', 'login_off', 'csrf'].includes(reason)) {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await ask(text('login_title'), [text('login_text'), link], [['', text('close'), 'plain']]);

            return;
        }
        const known = ['offline', 'changed'].includes(reason) ? reason : 'server';
        await ask(text('error_title'), [text('error_' + known)], [['', text('close'), 'plain']]);
    };

    /** Runs a job that waits for the server, one at a time. */
    const run = async (button, job) => {
        if (isBusy || !status) {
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

    const setText = (element, content) => {
        // Screen readers read only real changes.
        if (element.textContent !== content) {
            element.textContent = content;
        }
    };

    const getState = () => {
        if (!status.enabled) {
            return 'off';
        }

        return status.confirmed ? 'on' : 'asks';
    };

    const show = (newStatus, isForm = true) => {
        status = newStatus;
        const state = getState();
        const isOn = state === 'on';
        byId('status').dataset.state = state;
        const icon = { on: 'fa-check', off: 'fa-pause', asks: 'fa-triangle-exclamation' }[state];
        byId('status').querySelector('.qr-status__icon i').className = 'fa ' + icon;
        setText(byId('status-title'), text('state_' + state));
        setText(byId('status-text'), isOn ? amount('state_on_text', status.days) : text('state_' + state + '_text'));

        const toggle = byId('enabled');
        toggle.disabled = false;
        toggle.setAttribute('aria-checked', String(isOn));
        toggle.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');
        field.disabled = false;
        if (isForm) {
            field.value = status.days;
            markField(false);
        }
        byId('save').hidden = !isOn;

        byId('clock').hidden = status.longer === null;
        setText(byId('clock-text'), status.longer === null ? '' : text('clock_text', formatDay(status.now)));

        const { problem, last } = status;
        byId('result').hidden = false;
        byId('problem').hidden = !problem;
        setText(
            byId('problem'),
            problem ? formatTime(problem.at) + ': ' + text('problem_' + problem.reason, problem.file) : ''
        );
        setText(
            byId('last'),
            last ? text('last_some', formatTime(last.at), amount('photo', last.photos)) : text('last_none')
        );
        setText(
            byId('photos'),
            status.photos > 0
                ? text('photos_some', amount('photo', status.photos), formatDay(status.oldest))
                : text('photos_none')
        );
        byId('due-box').hidden = !isOn;
        const due = [status.due ? amount('due', status.due) : text('due_none')];
        if (status.waiting > 0) {
            due.push(amount('waiting', status.waiting));
        }
        if (status.unsure > 0) {
            due.push(amount('unsure', status.unsure));
        }
        setText(byId('due'), due.join(' '));
        byId('now').hidden = !isOn;
    };

    const markField = (isWrong) => {
        byId('days-error').hidden = !isWrong;
        field.toggleAttribute('aria-invalid', isWrong);
        if (isWrong) {
            field.focus();
        }
    };

    const readDays = () => {
        const days = Number(field.value);
        const isRight = field.value.trim() !== '' && Number.isInteger(days) && days >= 1 && days <= 365;
        markField(!isRight);

        return isRight ? days : null;
    };

    // ---------------------------------------------------------------- turn on

    /** The answer counts only for this number of days and this number of photos. */
    const askAndTurnOn = async (days, isMore = false) => {
        const { preview } = await request({ action: 'preview', days });
        const { count, from, to, unsure, waiting, ftp } = preview;
        const content = [];
        if (isMore) {
            content.push(text('question_more'));
        }
        content.push(create('p', 'qr-note', text('question_date', formatDay(preview.now))));
        if (count > 0) {
            content.push(
                formatDay(from) === formatDay(to)
                    ? text('question_day', amount('photo', count), formatDay(from))
                    : text('question_days', amount('photo', count), formatDay(from), formatDay(to)),
                text('question_undo')
            );
        } else {
            content.push(text('question_none'));
        }
        content.push(amount('question_later', days));
        if (waiting > 0) {
            content.push(amount('waiting', waiting));
        }
        if (unsure > 0) {
            content.push(amount('unsure', unsure));
        }
        if (ftp) {
            content.push(text('question_ftp'));
        }
        const answer = await ask(
            count > 0 ? text('question_title', amount('photo', count)) : amount('question_title_none', days),
            content,
            [
                ['', text('cancel'), 'plain'],
                [
                    'on',
                    count > 0 ? text('question_yes', amount('photo', count)) : text('question_yes_none'),
                    count > 0 ? 'danger' : ''
                ]
            ]
        );
        if (answer !== 'on') {
            return;
        }
        try {
            show((await request(null, { action: 'on', days, asked: count })).status);
            openToast(text('saved'), 'isSuccess', 4000);
        } catch (error) {
            if (error.reason !== 'more') {
                throw error;
            }
            // Photos became old enough while the question was open.
            await askAndTurnOn(days, true);
        }
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const days = readDays();
        if (days === null) {
            return;
        }
        run(byId('save'), async () => {
            if (getState() !== 'on' || days < status.days) {
                await askAndTurnOn(days);

                return;
            }
            try {
                show((await request(null, { action: 'on', days })).status);
                openToast(text('saved'), 'isSuccess', 4000);
            } catch (error) {
                // Another page changed the number.
                if (error.reason !== 'question') {
                    throw error;
                }
                await askAndTurnOn(days);
            }
        });
    });

    byId('enabled').addEventListener('click', (event) => {
        const button = event.currentTarget;
        if (button.getAttribute('aria-checked') === 'true') {
            run(button, async () => {
                show((await request(null, { action: 'off' })).status);
                openToast(text('turned_off'), 'isSuccess', 4000);
            });

            return;
        }
        const days = readDays();
        if (days !== null) {
            run(button, () => askAndTurnOn(days));
        }
    });

    byId('clock-right').addEventListener('click', (event) => run(event.currentTarget, () => askAndTurnOn(status.days)));

    // ---------------------------------------------------------------- delete now

    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    const deleteAll = async () => {
        let count = 0;
        let first = 1;
        isStopped = false;
        byId('now').disabled = true;
        byId('stop').hidden = false;
        byId('stop').focus();
        setText(byId('progress'), text('progress_start'));
        try {
            for (;;) {
                const { run: result } = await request(null, { action: 'run', first });
                count += result.deleted;
                if (result.state !== 'busy') {
                    first = 0;
                }
                if (result.state === 'done' || isStopped) {
                    break;
                }
                setText(
                    byId('progress'),
                    result.state === 'busy' ? text('progress_busy') : text('progress', count, count + result.left)
                );
                if (result.deleted === 0) {
                    await wait(BUSY_MS);
                }
                if (isStopped) {
                    break;
                }
            }
        } finally {
            byId('now').disabled = false;
            byId('stop').hidden = true;
            byId('now').focus();
            setText(byId('progress'), '');
        }
        show((await request()).status, false);
        const left = status.due > 0 && !isStopped ? ' ' + text('done_left') : '';
        setText(byId('progress'), amount('done', count) + left);
    };

    byId('stop').addEventListener('click', () => {
        isStopped = true;
    });

    byId('now').addEventListener('click', (event) =>
        run(event.currentTarget, async () => {
            show((await request()).status, false);
            if (getState() !== 'on' || status.due === 0) {
                setText(byId('progress'), text('due_none'));

                return;
            }
            const answer = await ask(
                text('question_title', amount('photo', status.due)),
                [amount('now_text', status.days), text('question_undo')],
                [
                    ['', text('cancel'), 'plain'],
                    ['now', text('now'), 'danger']
                ]
            );
            if (answer === 'now') {
                await deleteAll();
            }
        })
    );

    // ---------------------------------------------------------------- start

    const start = async () => {
        try {
            show((await request()).status);
        } catch (error) {
            byId('status-title').textContent = text('error_title');
            await showError(error);
        }
    };
    start();

    // The booth deletes while the page is open.
    setInterval(async () => {
        if (!status || isBusy || document.hidden || dialog.open) {
            return;
        }
        try {
            const answer = await request();
            if (!isBusy) {
                show(answer.status, Number(field.value) === status.days);
            }
        } catch (error) {
            photoboothTools.console.log('Photo cleanup: no new state', error.message);
        }
    }, REFRESH_MS);
});
