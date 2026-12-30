/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The page of the automatic backup (admin/backup). The start page does the daily backup, see api/outbox.php.
 * "Back up now" does the same with api/backup.php while this page is open.
 */
$(function () {
    const root = document.getElementById('backup');
    const form = document.getElementById('backup-form');
    if (!root || !form) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/backup.php';
    const REFRESH_MS = 10000;
    // Between two requests of "Back up now", if a guest is at the booth or the start page does the same
    const BUSY_MS = 5000;
    const PROBLEMS = ['gone', 'read_only', 'full', 'write_failed', 'read_failed', 'drives_failed', 'platform'];

    const byId = (id) => document.getElementById('backup-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['backup:' + key] ?? key
        );
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const formatTime = (seconds) =>
        new Date(seconds * 1000).toLocaleString([], {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: settings.timeZone
        });
    /** "19:00" as the field below shows it, for example "7:00 PM" */
    const formatClock = (time) =>
        new Date('2000-01-01T' + time).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    /** For example "820 MB" or "12.4 GB" */
    const formatSize = (bytes) =>
        bytes < 1e9 ? Math.ceil(bytes / 1e6).toLocaleString() + ' MB' : (bytes / 1e9).toFixed(1) + ' GB';
    const formatDrive = ({ letter, label }) => (label ? label + ' (' + letter + ':)' : letter + ':');

    const dialog = byId('dialog');
    const driveField = byId('drive');
    const timeField = byId('time');
    let status = null;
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
            // The first look at a full drive takes a while.
            response = await fetch(API, {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(600000)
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
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status);
    };

    const tell = (title, content) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'backup-dialog-title';
            const bar = create('div', 'qr-dialog__buttons');
            const close = create('button', 'qr-button qr-button--plain', text('close'));
            close.type = 'button';
            close.addEventListener('click', () => dialog.close());
            bar.append(close);
            dialog.replaceChildren(heading, ...content, bar);
            dialog.addEventListener('close', resolve, { once: true });
            dialog.showModal();
            close.focus();
        });

    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Automatic backup: ' + reason, error.message);
        if (['login', 'login_off', 'csrf'].includes(reason)) {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await tell(text('login_title'), [create('p', '', text('login_text')), link]);
        } else if (['drive', 'read_only', 'drives_failed'].includes(reason)) {
            markDrive(text(reason === 'drive' ? 'error_drive' : 'problem_' + reason));
            driveField.focus();
        } else {
            await tell(text('error_title'), [
                create('p', '', text(reason === 'offline' ? 'error_offline' : 'error_server'))
            ]);
        }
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

    const markDrive = (message) => {
        byId('drive-error').hidden = message === '';
        byId('drive-error').textContent = message;
        driveField.toggleAttribute('aria-invalid', message !== '');
    };

    const getProblem = ({ reason, needed, free, file }) => {
        if (reason === 'full' && needed) {
            return text('problem_full', formatSize(needed), formatSize(free));
        }

        return text('problem_' + (PROBLEMS.includes(reason) ? reason : 'failed'), file);
    };

    const show = (newStatus, isForm = true) => {
        status = newStatus;
        const { state, problem, last, progress } = status;
        const isOn = state !== 'off';
        // Colors and icons are those of the photo cleanup: on, off, and asks.
        const isBad = isOn && (status.old || problem !== null);
        const look = isBad ? 'asks' : isOn ? 'on' : 'off';
        byId('status').dataset.state = look;
        const icon = { on: 'fa-check', off: 'fa-pause', asks: 'fa-triangle-exclamation' }[look];
        byId('status').querySelector('.qr-status__icon i').className = 'fa ' + icon;
        const title = isOn && status.old ? 'old' : state === 'ready' && status.due ? 'due' : state;
        setText(byId('status-title'), text('state_' + title));
        setText(
            byId('status-text'),
            {
                off: () => text('state_off_text'),
                old: () => text('state_old_text'),
                problem: () => text('state_problem_text'),
                running: () => text('state_running_text'),
                due: () => text('state_due_text'),
                ready: () => text('state_ready_text', formatClock(status.time))
            }[title]()
        );

        const toggle = byId('enabled');
        toggle.disabled = false;
        toggle.setAttribute('aria-checked', String(isOn));
        toggle.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');
        if (isForm) {
            timeField.value = status.time;
            byId('time-error').hidden = true;
        }
        timeField.disabled = false;
        byId('save').hidden = !isOn;

        byId('result').hidden = !isOn;
        byId('problem').hidden = !problem;
        setText(byId('problem'), problem ? formatTime(problem.at) + ': ' + getProblem(problem) : '');
        setText(
            byId('last'),
            last
                ? text('last_some', formatTime(last.at), last.files.toLocaleString(), formatSize(last.bytes))
                : text('last_none')
        );
        setText(byId('count'), last ? text('count_some', last.count) : text('count_none'));
        byId('bar').hidden = !progress;
        if (progress) {
            byId('bar').value = progress.bytes > 0 ? progress.bytesDone / progress.bytes : 0;
        }
    };

    const showDrives = ({ drives, reason }) => {
        const before = driveField.value;
        const options = drives.map((drive) => {
            const option = new Option(
                text('drive_option', formatDrive(drive), formatSize(drive.free), formatSize(drive.total)),
                drive.letter
            );
            option.disabled = drive.readOnly;
            option.selected = before === '' ? drive.chosen : drive.letter === before;

            return option;
        });
        // The value is empty for "keep the drive that was chosen".
        if (status.drive && !drives.some((drive) => drive.chosen)) {
            options.unshift(new Option(text('drive_missing', formatDrive(status.drive)), ''));
        } else if (options.length !== 1 && !status.drive) {
            options.unshift(new Option(text(options.length === 0 ? 'drive_none' : 'drive_choose'), ''));
        }
        driveField.replaceChildren(...options);
        if (driveField.selectedIndex < 0) {
            driveField.selectedIndex = 0;
        }
        driveField.disabled = false;
        byId('search').disabled = false;
        markDrive(['platform', 'drives_failed'].includes(reason) ? text('problem_' + reason) : '');
    };

    const findDrives = async () => showDrives(await request({ action: 'drives' }));

    // ---------------------------------------------------------------- buttons

    const turnOn = async () => {
        byId('time-error').hidden = timeField.value !== '';
        timeField.toggleAttribute('aria-invalid', timeField.value === '');
        if (timeField.value === '') {
            timeField.focus();

            return;
        }
        if (driveField.value === '' && !status.drive) {
            throw new RequestError('drive');
        }
        markDrive('');
        const answer = await request({ action: 'on', time: timeField.value.slice(0, 5), drive: driveField.value });
        show(answer.status);
        openToast(text('saved'), 'isSuccess', 4000);
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        run(byId('save'), turnOn);
    });

    byId('enabled').addEventListener('click', (event) => {
        const button = event.currentTarget;
        run(button, async () => {
            if (button.getAttribute('aria-checked') !== 'true') {
                await turnOn();

                return;
            }
            show((await request({ action: 'off' })).status);
            openToast(text('turned_off'), 'isSuccess', 4000);
        });
    });

    byId('search').addEventListener('click', (event) => run(event.currentTarget, findDrives));

    byId('now').addEventListener('click', (event) =>
        run(event.currentTarget, async () => {
            setText(byId('progress'), text('progress_start'));
            try {
                for (;;) {
                    const answer = await request({ action: 'run' });
                    show(answer.status, false);
                    const { more, waiting } = answer.run;
                    const { progress, problem } = answer.status;
                    if (!more) {
                        setText(byId('progress'), problem ? '' : text('done'));
                        break;
                    }
                    if (waiting === 'visit') {
                        setText(byId('progress'), text('progress_busy'));
                    } else if (progress) {
                        setText(
                            byId('progress'),
                            text('progress', formatSize(progress.bytesDone), formatSize(progress.bytes))
                        );
                    }
                    if (waiting) {
                        await new Promise((resolve) => setTimeout(resolve, BUSY_MS));
                    }
                }
            } catch (error) {
                setText(byId('progress'), '');
                throw error;
            }
        })
    );

    // ---------------------------------------------------------------- start

    const start = async () => {
        try {
            show((await request()).status);
            await findDrives();
        } catch (error) {
            if (!status) {
                byId('status-title').textContent = text('error_title');
            }
            await showError(error);
        }
    };
    start();

    // The start page works while this page is open.
    setInterval(async () => {
        if (!status || isBusy || document.hidden || dialog.open) {
            return;
        }
        try {
            const answer = await request();
            if (!isBusy) {
                show(answer.status, false);
            }
        } catch (error) {
            photoboothTools.console.log('Automatic backup: no new state', error.message);
        }
    }, REFRESH_MS);
});
