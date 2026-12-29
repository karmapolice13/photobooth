/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast createEventPictures createEventForm createUsbCopy */
/*
 * The Events page (admin/events): the list of the events, and the questions before an event starts, ends, or loses
 * its photos. api/events.php has the rules and checks everything again.
 *
 * event-form.js has the form, usb-copy.js the copy for the hosts, and event-pictures.js the small pictures.
 */
$(function () {
    const root = document.getElementById('events');
    const list = document.getElementById('events-list');
    if (!root || !list) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/';
    const REFRESH_MS = 30000;
    const KIND_ICONS = { wedding: 'heart', baptism: 'dove', birthday: 'cake-candles', other: 'star' };

    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            // The same words as on the Booth Screens page
            settings.texts['events_' + key] ?? settings.texts[key] ?? settings.texts['screens:' + key] ?? key
        );
    /** For example "1 strip" or "1,200 strips" */
    const amount = (key, number) => text(key + (number === 1 ? '_one' : '_some'), number.toLocaleString());
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const createIcon = (name) => {
        const icon = create('i', 'fa fa-' + name);
        icon.setAttribute('aria-hidden', 'true');

        return icon;
    };
    const createButton = (label, look, onClick, icon = '') => {
        const button = create('button', 'qr-button' + look);
        button.type = 'button';
        button.append(...(icon ? [createIcon(icon), ' '] : []), label);
        button.addEventListener('click', onClick);

        return button;
    };
    const formatDate = (date) =>
        new Date(date + 'T12:00:00Z').toLocaleDateString([], {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC'
        });
    const formatTime = (seconds) =>
        new Date(seconds * 1000).toLocaleString([], {
            day: 'numeric',
            month: 'long',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: settings.timeZone
        });
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    const dialog = document.getElementById('events-dialog');
    let state = null;
    let isBusy = false;

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '', answer = {}) {
            super(message);
            this.reason = reason;
            this.field = answer?.field ?? '';
            this.data = answer?.data ?? {};
            this.needed = answer?.needed;
            this.free = answer?.free;
        }
    }

    const request = async (file, fields = null, isRepeated = false) => {
        let response;
        try {
            response = await fetch(API + file, {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                // Many photos take a while. A USB stick can be slow.
                signal: AbortSignal.timeout(fields?.action === 'delete_photos' ? 600000 : 130000)
            });
        } catch (error) {
            throw new RequestError('offline', String(error));
        }
        const answer = await response.json().catch(() => null);
        if (response.ok && answer) {
            return answer;
        }
        // The login may have changed the token. Nothing was done yet, so it is safe to send it again.
        if (answer?.reason === 'csrf' && !isRepeated && (await photoboothTools.refreshCsrfToken())) {
            return request(file, fields, true);
        }
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status, answer);
    };
    const send = (action, fields = {}) => request('events.php', { action, ...fields });

    // ---------------------------------------------------------------- questions and errors

    const fillDialog = async (title, content, buttons) => {
        if (dialog.open) {
            const closed = new Promise((resolve) => dialog.addEventListener('close', resolve, { once: true }));
            dialog.close();
            await closed;
        }
        const heading = create('h2', '', title);
        heading.id = 'events-dialog-title';
        const bar = create('div', 'qr-dialog__buttons');
        bar.append(...buttons);
        dialog.className = 'qr-dialog';
        dialog.replaceChildren(
            heading,
            ...content.map((item) => (typeof item === 'string' ? create('p', '', item) : item)),
            bar
        );
        dialog.returnValue = '';
    };
    /**
     * @param {string} title
     * @param {Array<string|HTMLElement>} content
     * @param {Array<Array<string>>} buttons Answer, label, look, and icon. The first one is the safe answer.
     * @param {object} options className, and onOpen(getButton) before it is shown
     * @returns {Promise<string>} The answer, or an empty string
     */
    const ask = async (title, content, buttons, { className = '', onOpen = null } = {}) => {
        const items = buttons.map(([value, label, look, icon]) => {
            const button = createButton(label, look ? ' qr-button--' + look : '', () => dialog.close(value), icon);
            button.dataset.answer = value;

            return button;
        });
        await fillDialog(title, content, items);
        if (className) {
            dialog.classList.add(className);
        }
        onOpen?.(items.at(-1));
        // Nothing is loading behind a question.
        root.querySelectorAll('[aria-busy]').forEach((button) => button.removeAttribute('aria-busy'));

        return new Promise((resolve) => {
            dialog.addEventListener('close', () => resolve(dialog.returnValue), { once: true });
            dialog.showModal();
            items[0].focus({ preventScroll: true });
            dialog.scrollTop = 0;
        });
    };
    /** For the animation menu, which makes its buttons itself */
    const openDialog = (title, content, buttons) => {
        const closeButton = createButton(text('close'), ' qr-button--plain', () => dialog.close());
        fillDialog(title, content, [closeButton, ...buttons]);
        dialog.showModal();
        closeButton.focus({ preventScroll: true });
        dialog.scrollTop = 0;
    };

    const getLoginLink = () => {
        const link = create('a', 'qr-button', text('login'));
        link.href = settings.loginUrl;
        link.target = '_blank';

        return link;
    };

    const ERRORS = ['offline', 'not_found', 'damaged', 'running', 'printing', 'storage'];
    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Events: ' + reason, error.message);
        const isLogin = ['login', 'login_off', 'csrf'].includes(reason);
        await ask(
            text(isLogin ? 'login_title' : 'error_title'),
            isLogin
                ? [text('login_text'), getLoginLink()]
                : [text('error_' + (ERRORS.includes(reason) ? reason : 'server'))],
            [['', text('close'), 'plain']]
        );
    };

    /** Runs a job that waits for the server, one at a time. */
    const run = async (button, job) => {
        if (isBusy) {
            return;
        }
        isBusy = true;
        root.classList.add('is-busy');
        button?.setAttribute('aria-busy', 'true');
        try {
            await job();
        } catch (error) {
            await showError(error);
            // Another page may have changed it.
            if (['not_found', 'damaged', 'running'].includes(error.reason)) {
                await load();
            }
        } finally {
            isBusy = false;
            root.classList.remove('is-busy');
            button?.removeAttribute('aria-busy');
        }
    };

    const formatSeconds = (seconds) => Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');

    /**
     * The booth refused, because guests use it. It counts down, and staff try again by hand.
     * @param {RequestError} error visit (with the seconds) or printing
     * @param {string} label What they try again
     */
    const askAgain = async ({ reason, data }, label) => {
        const isVisit = reason === 'visit';
        const end = Date.now() + (isVisit ? Math.max(1, Number(data.seconds) || 1) : 0) * 1000;
        const words = create('p', '', text(isVisit ? 'visit_text' : 'printing_text'));
        const time = create('p', 'events-countdown');
        time.setAttribute('role', 'timer');
        const ready = create('p');
        ready.setAttribute('role', 'status');
        let timer = null;
        const answer = await ask(
            text(isVisit ? 'visit_title' : 'printing_title'),
            [words, time, ready],
            [
                ['', text('cancel'), 'plain'],
                ['again', label, '', 'rotate-right']
            ],
            {
                onOpen: (button) => {
                    const tick = () => {
                        const left = Math.ceil((end - Date.now()) / 1000);
                        button.disabled = left > 0;
                        time.hidden = left <= 0;
                        time.textContent = text('visit_wait', formatSeconds(Math.max(0, left)));
                        if (left <= 0) {
                            clearInterval(timer);
                            if (isVisit) {
                                ready.textContent = text('visit_ready');
                                button.focus();
                            }
                        }
                    };
                    timer = setInterval(tick, 250);
                    tick();
                }
            }
        );
        clearInterval(timer);

        return answer === 'again';
    };
    /** Sends a request until it works or staff give up. Null if they did. */
    const sendWhenFree = async (label, action, fields) => {
        for (;;) {
            try {
                return await send(action, fields);
            } catch (error) {
                if (!['visit', 'printing'].includes(error.reason)) {
                    throw error;
                }
                if (!(await askAgain(error, label))) {
                    return null;
                }
            }
        }
    };

    // ---------------------------------------------------------------- start and end

    const findEvent = (id) => state?.events.find((event) => event.id === id) ?? null;
    const createList = (items) => {
        const element = create('ul', 'events-problems');
        items.forEach((item) => {
            const row = create('li');
            row.append(createIcon('triangle-exclamation'), create('span', '', item));
            element.append(row);
        });

        return element;
    };

    const start = async (event, button) => {
        await run(button, async () => {
            const other = findEvent(state.running?.id);
            if (other) {
                await ask(
                    text('other_title'),
                    [text('other_text', other.name, event.name)],
                    [['', text('close'), 'plain']]
                );

                return;
            }
            const [{ problems: found }, screens, strips] = await Promise.all([
                send('problems', { id: event.id }),
                request('screens.php'),
                request('strips.php?action=list')
            ]);
            const nameDesign = (id) => strips.designs.find((design) => design.id === id)?.name ?? id;
            const describe = ({ reason, detail }) => {
                const known = {
                    design_missing: () => text('problem_design_missing'),
                    design_broken: () => text('problem_design_broken', nameDesign(detail)),
                    screen_missing: () => text('problem_screen_missing'),
                    date: () => text('problem_date', formatDate(detail)),
                    download_not_ready: () => text('problem_download'),
                    paper_full: () => text('problem_paper_full'),
                    paper_strips: () => text('problem_paper_strips'),
                    paper_unknown: () => text('problem_paper_unknown')
                };

                return known[reason]?.() ?? text('problem_other');
            };
            let problems = found;
            for (;;) {
                const broken = problems.filter(({ field }) => field === 'designs');
                const canStart = broken.length < event.designs.length;
                const isAgain = event.started_at !== null;
                const designs = create('div', 'events-ask__designs');
                designs.append(
                    ...event.designs
                        .filter((id) => !broken.some(({ detail }) => detail === id))
                        .map((id) =>
                            pictures.createDesign(
                                strips.designs.find((design) => design.id === id),
                                120
                            )
                        )
                );
                const answer = await ask(
                    text(canStart ? 'start_title' : 'start_blocked_title', event.name),
                    [
                        ...(problems.length > 0 ? [createList(problems.map(describe))] : []),
                        ...(canStart ? [] : [text('start_blocked_text')]),
                        pictures.createStart(event, screens.own),
                        ...(canStart ? [designs, text(isAgain ? 'start_again_text' : 'start_text')] : [])
                    ],
                    [
                        ['', text('cancel'), 'plain'],
                        ...(problems.some(({ field }) => field !== 'date')
                            ? [['edit', text('edit'), 'plain', 'pen']]
                            : []),
                        ...(canStart
                            ? [['start', text(problems.length > 0 ? 'start_anyway' : 'start'), '', 'play']]
                            : [])
                    ],
                    { className: 'events-ask' }
                );
                if (answer === 'edit') {
                    setTimeout(() => edit(event));
                }
                if (answer !== 'start') {
                    return;
                }
                try {
                    const result = await sendWhenFree(text('try_again'), 'start', {
                        id: event.id,
                        confirmed: problems.length > 0 ? '1' : '0'
                    });
                    if (result) {
                        show(result);
                        openToast(text('started', event.name), 'isSuccess', 6000);
                        document.getElementById('events-running-title')?.focus();
                    }

                    return;
                } catch (error) {
                    if (error.reason === 'other_running') {
                        await load();
                        await ask(text('other_title'), [text('other_short')], [['', text('close'), 'plain']]);

                        return;
                    }
                    // Something changed while the question was open.
                    if (!['confirm', 'no_design'].includes(error.reason)) {
                        throw error;
                    }
                    problems = error.data.problems;
                }
            }
        });
    };

    const end = async (event, button) => {
        await run(button, async () => {
            const answer = await ask(
                event ? text('end_title', event.name) : text('end_problem_title'),
                event
                    ? [text('end_text'), text('end_photos'), text('end_again')]
                    : [text('end_problem_text'), text('end_photos')],
                [
                    ['', text('cancel'), 'plain'],
                    ['end', text(event ? 'end' : 'end_problem'), '', event ? 'flag-checkered' : 'check']
                ]
            );
            if (answer !== 'end') {
                return;
            }
            const result = await sendWhenFree(text('try_again'), 'end');
            if (result) {
                show(result);
                openToast(text('ended'), 'isSuccess', 6000);
            }
        });
    };

    // ---------------------------------------------------------------- copy and delete

    const copy = (event, button) =>
        run(button, async () => {
            const answer = await send('copy', { id: event.id });
            show(answer);
            openToast(text('copied', event.name), 'isSuccess', 5000);
            showCard(answer.saved);
        });

    const countPhotos = ({ strips, photos }) => {
        const words = [
            ...(strips > 0 ? [amount('count_strips', strips)] : []),
            ...(photos > 0 ? [amount('count_photos', photos)] : [])
        ];

        return words.length === 2 ? text('and', ...words) : (words[0] ?? text('no_photos'));
    };
    const getMissing = (photos, copied) =>
        copied ? { strips: copied.missing_strips, photos: copied.missing_photos } : photos;
    const isAny = ({ strips, photos }) => strips + photos > 0;

    /** True if the photos were deleted. It asks once more if they are not on a stick. */
    const deletePhotos = async (id, button) => {
        let isDone = false;
        await run(button, async () => {
            const event = findEvent(id);
            if (!event) {
                return;
            }
            let numbers;
            for (;;) {
                try {
                    await send('delete_photos', { id, confirmed: '0' });

                    return;
                } catch (error) {
                    if (error.reason === 'visit' && (await askAgain(error, text('try_again')))) {
                        continue;
                    }
                    if (error.reason === 'visit') {
                        return;
                    }
                    if (error.reason !== 'confirm') {
                        throw error;
                    }
                    numbers = error.data;
                }
                break;
            }
            const { photos, copied } = numbers;
            if (!isAny(photos)) {
                await ask(text('delete_photos'), [text('no_photos_text')], [['', text('close'), 'plain']]);

                return;
            }
            const missing = getMissing(photos, copied);
            const isMissing = isAny(missing);
            const words = isMissing
                ? create('p', 'qr-note qr-note--error', text('delete_photos_missing', countPhotos(missing)))
                : create('p', 'qr-note', text('delete_photos_copied', formatTime(copied.at)));
            const first = await ask(
                text('delete_photos_title', event.name),
                [text('delete_photos_text', countPhotos(photos)), words, text('delete_photos_rest')],
                [
                    ['', text('cancel'), 'plain'],
                    ['delete', text(isMissing ? 'next' : 'delete_photos'), 'danger', isMissing ? '' : 'trash']
                ]
            );
            if (first !== 'delete') {
                return;
            }
            if (isMissing) {
                const second = await ask(
                    text('delete_sure_title'),
                    [text('delete_sure_text', countPhotos(missing))],
                    [
                        ['', text('delete_sure_no')],
                        ['delete', text('delete_sure_yes'), 'danger', 'trash']
                    ]
                );
                if (second !== 'delete') {
                    return;
                }
            }
            const result = await sendWhenFree(text('try_again'), 'delete_photos', { id, confirmed: '1' });
            if (!result) {
                return;
            }
            isDone = true;
            show(result);
            const { waiting, left } = result.deleted;
            if (waiting + left === 0) {
                openToast(text('photos_deleted', countPhotos(photos)), 'isSuccess', 6000);

                return;
            }
            await ask(
                text('photos_left_title'),
                [
                    ...(waiting > 0 ? [amount('photos_waiting', waiting)] : []),
                    ...(left > 0 ? [amount('photos_in_use', left)] : [])
                ],
                [['', text('close'), 'plain']]
            );
        });

        return isDone;
    };

    const deleteEvent = async (event, button) => {
        let isPhotosNext = false;
        await run(button, async () => {
            const name = event.name ?? text('damaged_name');
            const askForPhotos = async (count) => {
                const isDamaged = Boolean(event.reason);
                const answer = await ask(
                    text('delete_has_photos_title', name),
                    [
                        amount(isDamaged ? 'delete_damaged_photos' : 'delete_has_photos', count),
                        text(isDamaged ? 'delete_repair_first' : 'delete_photos_first')
                    ],
                    [
                        ['', text('cancel'), 'plain'],
                        isDamaged
                            ? ['repair', text('repair'), '', 'screwdriver-wrench']
                            : ['photos', text('delete_photos'), 'danger', 'trash']
                    ]
                );
                isPhotosNext = answer === 'photos';
                if (answer === 'repair') {
                    setTimeout(() => edit(event));
                }
            };
            if (event.summary && isAny(event.summary.photos)) {
                await askForPhotos(event.summary.photos.strips + event.summary.photos.photos);

                return;
            }
            const answer = await ask(
                text('delete_title', name),
                [text('delete_text')],
                [
                    ['', text('cancel'), 'plain'],
                    ['delete', text('delete'), 'danger', 'trash']
                ]
            );
            if (answer !== 'delete') {
                return;
            }
            try {
                show(await send('delete', { id: event.id }));
                openToast(text('deleted'), 'isSuccess', 5000);
            } catch (error) {
                if (error.reason === 'running' && event.reason) {
                    await ask(text('error_title'), [text('damaged_running')], [['', text('close'), 'plain']]);

                    return;
                }
                if (error.reason !== 'photos') {
                    throw error;
                }
                await askForPhotos(Number(error.data.count) || 1);
            }
        });
        if (isPhotosNext) {
            await deletePhotos(event.id, null);
        }
    };

    /** The actions that are not needed every day */
    const askMore = async (event, actions) => {
        const items = create('div', 'events-actions');
        const answer = ask(event.name, [items], [['', text('close'), 'plain']]);
        items.append(
            ...actions.map(([key, icon, job, look = 'plain']) =>
                createButton(
                    text(key),
                    ' qr-button--' + look,
                    () => {
                        dialog.addEventListener('close', () => setTimeout(job), { once: true });
                        dialog.close();
                    },
                    icon
                )
            )
        );
        await answer;
    };

    // ---------------------------------------------------------------- list

    const createFacts = (facts) => {
        const box = create('dl', 'events-facts');
        facts.filter(Boolean).forEach(([key, value, note = '']) => {
            const item = create('div');
            item.append(create('dt', '', text('fact_' + key)), create('dd', '', value));
            if (note) {
                item.lastChild.append(create('small', '', note));
            }
            box.append(item);
        });

        return box;
    };
    const getCopyState = ({ photos, copied }) => {
        if (!isAny(photos)) {
            return copied ? [text('copy_done'), formatTime(copied.at)] : null;
        }
        if (!copied) {
            return [text('copy_none')];
        }
        const missing = getMissing(photos, copied);

        return isAny(missing)
            ? [text('copy_part'), text('copy_missing', countPhotos(missing))]
            : [text('copy_done'), formatTime(copied.at)];
    };
    const getFacts = (event, isRunning) => {
        const { strips, sheets, retakes, photos, incomplete } = event.summary;
        const copyState = getCopyState(event.summary);
        const limit = event.print_limit;

        return [
            ['strips', strips.toLocaleString(), retakes > 0 ? amount('retakes', retakes) : ''],
            [
                'sheets',
                isRunning && limit > 0
                    ? text('sheets_of', sheets.toLocaleString(), limit.toLocaleString())
                    : sheets.toLocaleString(),
                incomplete ? text('incomplete') : ''
            ],
            ['photos', countPhotos(photos)],
            copyState ? ['copy', ...copyState] : null
        ];
    };
    const createDesignCounts = ({ designs }) => {
        const counted = designs.filter(({ strips }) => strips > 0);
        if (counted.length < 2) {
            return [];
        }
        const words = counted.map(({ name, strips }) => `${name}: ${strips.toLocaleString()}`).join(' · ');

        return [create('p', 'events-quiet', text('by_design') + ' ' + words)];
    };
    const createHead = (event, isRunning = false) => {
        const head = create('div', 'events-card__head');
        const icon = create('span', 'events-card__kind');
        icon.append(createIcon(KIND_ICONS[event.kind] ?? 'star'));
        const words = create('div');
        const name = create(isRunning ? 'h2' : 'h3', '', event.name);
        words.append(name, create('p', 'events-quiet', text('kind_' + event.kind) + ' · ' + formatDate(event.date)));
        head.append(icon, words);

        return { head, words, name };
    };
    const keepFocus = (button, key) => {
        button.dataset.focus = key;

        return button;
    };
    const createActions = (event, buttons) => {
        const bar = create('div', 'events-buttons');
        bar.append(
            ...buttons.map(([key, look, icon, job]) => {
                const button = createButton(text(key), look, ({ currentTarget }) => job(currentTarget), icon);
                if (key !== 'end') {
                    button.setAttribute('aria-label', text(key) + ': ' + (event.name ?? text('damaged_name')));
                }

                return keepFocus(button, event.id + key);
            })
        );

        return bar;
    };
    const PLAIN = ' qr-button--plain';

    const createRunning = (event) => {
        const card = create('section', 'qr-card events-card events-card--running');
        card.dataset.event = event.id;
        card.setAttribute('aria-labelledby', 'events-running-title');
        const { head, words, name } = createHead(event, true);
        name.id = 'events-running-title';
        name.tabIndex = -1;
        const mark = create('p', 'events-card__mark', text('running_since', formatTime(state.running.since)));
        words.prepend(mark);
        const hasPhotos = isAny(event.summary.photos);
        card.append(
            head,
            createFacts(getFacts(event, true)),
            ...createDesignCounts(event.summary),
            createActions(event, [
                ['end', '', 'flag-checkered', (button) => end(event, button)],
                ['edit', PLAIN, 'pen', () => edit(event)],
                ...(hasPhotos ? [['usb_copy', PLAIN, 'copy', () => usb.open(event.id)]] : []),
                [
                    'more',
                    PLAIN,
                    'ellipsis',
                    () =>
                        askMore(event, [
                            ['copy', 'clone', () => copy(event)],
                            ...(hasPhotos ? [['delete_photos', 'trash', () => deletePhotos(event.id), 'danger']] : [])
                        ])
                ]
            ])
        );

        return card;
    };

    const hasStarted = ({ started_at: startedAt, summary }) =>
        startedAt !== null || summary.strips > 0 || isAny(summary.photos);
    const createEvent = (event) => {
        const card = create('article', 'qr-card events-card');
        card.dataset.event = event.id;
        const { head, words } = createHead(event);
        const hasPhotos = isAny(event.summary.photos);
        // Without its own file about the start, the photos still say it.
        const wasStarted = hasStarted(event);
        card.append(head);
        if (event.summary.remind) {
            const reminder = create('p', 'events-card__remind', '');
            reminder.append(createIcon('bell'), create('span', '', text('remind')));
            card.append(reminder);
        }
        if (wasStarted) {
            card.append(createFacts(getFacts(event, false)), ...createDesignCounts(event.summary));
        } else {
            card.classList.add('events-card--planned');
            words.append(
                create(
                    'p',
                    'events-quiet',
                    amount('design_count', event.designs.length) +
                        (event.date < state.defaults.date ? ' · ' + text('date_over') : '')
                )
            );
        }
        const more = [
            ...(wasStarted ? [['start_again', 'play', () => start(event)]] : []),
            ...(hasPhotos ? [['edit', 'pen', () => edit(event)]] : []),
            ['copy', 'clone', () => copy(event)],
            ['delete', 'trash', () => deleteEvent(event), 'danger']
        ];
        card.append(
            createActions(event, [
                ...(wasStarted ? [] : [['start', '', 'play', (button) => start(event, button)]]),
                ...(hasPhotos
                    ? [
                          ['usb_copy', PLAIN, 'copy', () => usb.open(event.id)],
                          ['delete_photos', PLAIN, 'trash', (button) => deletePhotos(event.id, button)]
                      ]
                    : [['edit', PLAIN, 'pen', () => edit(event)]]),
                ['more', PLAIN, 'ellipsis', () => askMore(event, more)]
            ])
        );

        return card;
    };

    const createDamaged = (event) => {
        const card = create('article', 'qr-card qr-card--warning events-card');
        card.dataset.event = event.id;
        card.append(
            create('h3', '', text('damaged_name')),
            create('p', '', text('damaged_text')),
            createActions(event, [
                ['repair', '', 'screwdriver-wrench', () => edit(event)],
                ['delete', PLAIN, 'trash', (button) => deleteEvent(event, button)]
            ])
        );

        return card;
    };

    const createProblem = (problem) => {
        const card = create('section', 'qr-card qr-card--warning events-card');
        card.id = 'events-problem';
        card.setAttribute('aria-labelledby', 'events-problem-title');
        const title = create('h2', '', text('stopped_title'));
        title.id = 'events-problem-title';
        const known = ['running_damaged', 'event_missing', 'event_damaged'].includes(problem);
        card.append(
            title,
            create('p', '', text(known ? 'stopped_' + problem : 'stopped_running_damaged')),
            create('p', '', text('stopped_now')),
            createActions({ id: 'problem', name: title.textContent }, [
                ['end_problem', '', 'check', (button) => end(null, button)]
            ])
        );

        return card;
    };

    /** Staff have to change the printer by hand, before an event and after it. */
    const createPaperNote = (paper) => {
        const card = create('section', 'qr-card qr-card--warning events-card');
        card.id = 'events-paper';
        card.setAttribute('aria-labelledby', 'events-paper-title');
        const title = create('h2', '', text('paper_title'));
        title.id = 'events-paper-title';
        card.append(
            title,
            create('p', '', text(paper === 'full' ? 'paper_full' : 'paper_strips')),
            create('p', '', text('paper_how'))
        );

        return card;
    };

    const createSection = (key, events) => {
        const section = create('section', 'events-section');
        const title = create('h2', '', text(key));
        title.id = 'events-section-' + key;
        section.setAttribute('aria-labelledby', title.id);
        section.append(title, ...events.map(createEvent));

        return section;
    };

    let shown = '';
    const show = (answer) => {
        state = { ...answer };
        const content = JSON.stringify([state.events, state.running, state.problem, state.paper]);
        // A finger or a screen reader never loses its place for nothing.
        if (content === shown) {
            return;
        }
        shown = content;
        const focus = list.contains(document.activeElement) ? document.activeElement.dataset.focus : null;
        const running = findEvent(state.running?.id);
        const damaged = state.events.filter(({ reason }) => reason);
        const rest = state.events.filter((event) => !event.reason && event !== running);
        // The next one first
        const planned = rest.filter((event) => !hasStarted(event)).reverse();
        const past = rest.filter(hasStarted);
        const head = create('div', 'events-head');
        head.append(
            create('p', '', text('intro')),
            keepFocus(
                createButton(text('new'), '', () => edit(null), 'plus'),
                'new'
            )
        );
        const empty = create('section', 'qr-card events-empty');
        empty.append(
            createIcon('calendar-days'),
            create('h2', '', text('empty_title')),
            create('p', '', text('empty_text')),
            keepFocus(
                createButton(text('empty_new'), '', () => edit(null), 'plus'),
                'new'
            )
        );
        const hasEvents = state.events.length > 0;
        list.replaceChildren(
            ...(state.problem ? [createProblem(state.problem)] : []),
            ...(state.paper ? [createPaperNote(state.paper)] : []),
            ...(running ? [createRunning(running)] : []),
            ...(hasEvents ? [head] : [empty]),
            ...damaged.map(createDamaged),
            ...(planned.length > 0 ? [createSection('planned', planned)] : []),
            ...(past.length > 0 ? [createSection('past', past)] : [])
        );
        if (focus) {
            [...list.querySelectorAll('[data-focus]')].find((item) => item.dataset.focus === focus)?.focus();
        }
    };

    const load = async () => show(await request('events.php'));

    const showCard = (id) => {
        const card = [...list.querySelectorAll('[data-event]')].find((item) => item.dataset.event === id);
        card?.scrollIntoView({ block: 'center' });
        card?.querySelector('.events-buttons button')?.focus({ preventScroll: true });
    };

    // ---------------------------------------------------------------- form and USB copy

    const pictures = createEventPictures({ settings, text, create, createIcon });
    const form = createEventForm({
        element: document.getElementById('events-form'),
        dialog,
        settings,
        pictures,
        text,
        amount,
        create,
        createIcon,
        createButton,
        ask,
        openDialog,
        run,
        request,
        showError,
        onClose: async (answer, id) => {
            list.hidden = false;
            if (answer) {
                show(answer);
                openToast(text('saved'), 'isSuccess', 5000);
            }
            showCard(id);
            if (!answer) {
                await load().catch(showError);
            }
        }
    });
    const edit = (event) =>
        run(null, async () => {
            await form.open(event, state.defaults);
            list.hidden = !document.getElementById('events-form').hidden;
        });
    const usb = createUsbCopy({
        element: document.getElementById('events-usb'),
        text,
        amount,
        create,
        createIcon,
        createButton,
        ask,
        openToast,
        request,
        showError,
        getLoginLink,
        getEvent: findEvent,
        onDone: () => load().catch((error) => photoboothTools.console.log('Events: no new state', error.message)),
        deletePhotos
    });

    // ---------------------------------------------------------------- start

    const open = async () => {
        while (!state) {
            try {
                await load();
            } catch (error) {
                list.firstElementChild.textContent = text('error_title');
                await showError(error);
                if (error.reason !== 'offline') {
                    return;
                }
                await wait(5000);
            }
        }
        await usb.load().catch((error) => photoboothTools.console.log('Events: no USB copy', error.message));
    };
    open();

    // Guests take photos while the page is open.
    setInterval(async () => {
        if (!state || isBusy || document.hidden || dialog.open || list.hidden) {
            return;
        }
        try {
            const answer = await request('events.php');
            if (!isBusy && !dialog.open && !list.hidden) {
                show(answer);
            }
        } catch (error) {
            photoboothTools.console.log('Events: no new state', error.message);
        }
    }, REFRESH_MS);
});
