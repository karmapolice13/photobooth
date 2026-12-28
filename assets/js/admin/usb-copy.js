/* exported createUsbCopy */
/*
 * The USB copy of the Events page (admin/events): staff choose a stick, and a card shows the progress. api/usbCopy.php
 * copies for about a second in each request and checks everything. This page only asks for the next step, one after
 * the other, and picks up a copy that was going on when it opened.
 */
/**
 * @param {object} page What the page shares: element, text(), amount(), formatTime(), create(), createIcon(),
 *     createButton(), ask(), request(), showError(), getLoginLink(), getEvent(), onDone(), and deletePhotos()
 * @returns {{open: Function, load: Function, isRunning: Function}}
 */
// eslint-disable-next-line no-unused-vars
function createUsbCopy(page) {
    const { element, text, amount, create, createIcon, createButton, ask, request, showError, getLoginLink } = page;
    const { getEvent, onDone, deletePhotos } = page;
    // Between two steps while guests use the booth, and after a request without an answer
    const WAIT_MS = 5000;
    const WAITS = ['visit', 'print', 'busy'];
    const LOGIN = ['login', 'login_off', 'csrf'];

    let copy = { state: 'none' };
    let isLooping = false;
    // Staff tapped "Stop". The step that runs is finished first.
    let isStopping = false;
    let wake = null;

    const send = (action, fields = {}) => request('usbCopy.php', { action, ...fields });
    const wait = (ms) =>
        new Promise((resolve) => {
            const timer = setTimeout(resolve, ms);
            wake = () => {
                clearTimeout(timer);
                resolve();
            };
        });
    // Windows counts like this, too.
    const formatBytes = (bytes) => {
        const [size, unit] = bytes >= 1073741824 ? [bytes / 1073741824, 'GB'] : [bytes / 1048576, 'MB'];
        const digits = unit === 'GB' && size < 100 ? 1 : 0;

        return size.toLocaleString([], { maximumFractionDigits: digits }) + ' ' + unit;
    };
    const nameDrive = ({ letter, drive, label }) => (label ? `${label} (${letter ?? drive}:)` : `${letter ?? drive}:`);

    // ---------------------------------------------------------------- the card

    const card = create('section', 'qr-card events-usb');
    card.setAttribute('aria-labelledby', 'events-usb-title');
    const icon = create('span', 'qr-status__icon');
    const title = create('h2');
    title.id = 'events-usb-title';
    const message = create('p');
    const words = create('div');
    words.setAttribute('role', 'status');
    words.append(title, message);
    const head = create('div', 'qr-status__head');
    head.append(icon, words);
    const bar = create('progress', 'events-usb__bar');
    bar.setAttribute('aria-labelledby', title.id);
    const count = create('p', 'events-usb__count');
    const more = create('div', 'events-usb__more');
    const buttons = create('div', 'events-buttons');
    card.append(head, bar, count, more, buttons);
    element.append(card);

    const setText = (target, content) => {
        // Screen readers read only real changes.
        if (target.textContent !== content) {
            target.textContent = content;
        }
    };

    const show = (state, content) => {
        const { files, copied, skipped, missing, bytes, bytesDone } = copy;
        const isGoing = ['copying', 'waiting', 'paused'].includes(state);
        element.hidden = false;
        card.dataset.state = state;
        const symbol = { copying: 'copy', waiting: 'hourglass-half', done: 'check' }[state] ?? 'triangle-exclamation';
        if (icon.dataset.icon !== symbol) {
            icon.dataset.icon = symbol;
            icon.replaceChildren(createIcon(symbol));
        }
        setText(title, text('usb_' + state + '_title', copy.name));
        setText(message, content);
        bar.hidden = state === 'done';
        bar.max = Math.max(1, bytes);
        bar.value = bytesDone;
        count.hidden = state === 'done';
        const done = copied + skipped + missing;
        setText(
            count,
            text('usb_count', done.toLocaleString(), files.toLocaleString(), nameDrive(copy)) +
                (state === 'copying' ? ' ' + text('usb_keep_in') : '')
        );
        const parts = [];
        if (state === 'done') {
            if (missing > 0) {
                parts.push(create('p', 'qr-note', amount('usb_missing', missing)));
            }
            const folder = create('p', '', text('usb_folder') + ' ');
            folder.append(create('strong', 'events-usb__folder', copy.folder));
            const eject = create('p', 'events-usb__eject');
            eject.append(createIcon('eject'), create('span', '', text('usb_eject', nameDrive(copy))));
            parts.push(folder, eject);
            if (!copy.remembered) {
                parts.push(create('p', 'qr-note', text('usb_not_remembered')));
            }
            if (getEvent(copy.event)?.running) {
                parts.push(create('p', '', text('usb_event_runs')));
            }
        }
        // Buttons are made again only for another state, so a finger or the focus never loses one.
        const key = state + copy.event + copy.startedAt;
        if (more.dataset.key !== key || state === 'done') {
            more.replaceChildren(...parts);
        }
        if (buttons.dataset.key !== key) {
            const hadFocus = buttons.contains(document.activeElement);
            buttons.replaceChildren(...createButtons(state));
            if (hadFocus) {
                buttons.firstElementChild?.focus();
            }
        }
        more.dataset.key = key;
        buttons.dataset.key = key;
        more.hidden = more.children.length === 0;
        buttons.classList.toggle('events-buttons--end', isGoing);
    };

    const createButtons = (state) => {
        if (state === 'done') {
            const event = getEvent(copy.event);
            const canDelete = event && !event.running && !event.reason;

            return [
                createButton(text('usb_close'), '', close),
                ...(canDelete
                    ? [
                          createButton(
                              text('delete_photos'),
                              ' qr-button--danger',
                              async () => {
                                  if (await deletePhotos(event.id)) {
                                      await close();
                                  }
                              },
                              'trash'
                          )
                      ]
                    : [])
            ];
        }
        if (state === 'stopped') {
            return [
                createButton(text('usb_continue'), '', goOn, 'play'),
                createButton(text('usb_other'), ' qr-button--plain', () => open(copy.event, copy)),
                createButton(text('usb_close'), ' qr-button--plain', close)
            ];
        }

        return [
            ...(state === 'paused' ? [createButton(text('try_again'), '', loop, 'rotate-right')] : []),
            createButton(
                text('usb_stop'),
                ' qr-button--plain',
                (event) => {
                    event.currentTarget.disabled = true;
                    if (!isLooping) {
                        close();

                        return;
                    }
                    isStopping = true;
                    wake?.();
                },
                'stop'
            )
        ];
    };

    const draw = () => {
        const { state, waiting, reason } = copy;
        if (state === 'copying') {
            show('copying', text('usb_copying_text'));
        } else if (state === 'waiting') {
            show('waiting', text('usb_waiting_' + (WAITS.includes(waiting) ? waiting : 'busy')));
        } else if (state === 'stopped') {
            show('stopped', getReason(reason));
        } else if (state === 'done') {
            show('done', amount('usb_done', copy.copied + copy.skipped));
        } else {
            element.hidden = true;
        }
    };

    const REASONS = [
        'gone',
        'changed',
        'full',
        'read_only',
        'write_failed',
        'verify_failed',
        'folder',
        'drives_failed'
    ];
    const getReason = (reason) => text('usb_reason_' + (REASONS.includes(reason) ? reason : 'write_failed'));

    // ---------------------------------------------------------------- one step after the other

    /** Copies until the server says that it is done or stopped. */
    const loop = async () => {
        if (isLooping) {
            return;
        }
        isLooping = true;
        isStopping = false;
        try {
            while (!isStopping) {
                let pause = 0;
                try {
                    copy = (await send('step')).copy;
                    draw();
                    if (!['copying', 'waiting'].includes(copy.state)) {
                        break;
                    }
                    pause = copy.state === 'waiting' ? WAIT_MS : 0;
                } catch (error) {
                    if (LOGIN.includes(error.reason)) {
                        show('paused', text('login_text'));
                        more.hidden = false;
                        more.replaceChildren(getLoginLink());

                        return;
                    }
                    // Nothing is lost. The next step goes on where this one stopped.
                    show('waiting', text('usb_waiting_offline'));
                    pause = WAIT_MS;
                }
                if (pause > 0 && !isStopping) {
                    await wait(pause);
                }
            }
        } finally {
            isLooping = false;
        }
        if (isStopping) {
            isStopping = false;
            await close();
        } else {
            // "Copied" in the list of the events
            await onDone();
            draw();
        }
    };

    /** Forgets the copy. What is on the stick stays there. */
    const close = async () => {
        const wasGoing = ['copying', 'waiting'].includes(copy.state);
        try {
            copy = (await send('cancel')).copy;
            draw();
            if (wasGoing) {
                page.openToast(text('usb_stopped_toast'), 'isSuccess', 6000);
            }
        } catch (error) {
            buttons.dataset.key = '';
            draw();
            await showError(error);
        }
    };

    const start = async (fields) => {
        copy = (await send('start', fields)).copy;
        draw();
        card.scrollIntoView({ block: 'nearest' });
        // Not awaited, so the rest of the page can be used in the meantime.
        loop();
    };

    /** The same stick with the same choice. What is there already is found and skipped. */
    const goOn = async (event) => {
        const button = event.currentTarget;
        button.setAttribute('aria-busy', 'true');
        button.disabled = true;
        const before = copy;
        try {
            await start({
                event: copy.event,
                drive: copy.drive,
                strips: copy.strips ? '1' : '0',
                photos: copy.photos ? '1' : '0'
            });
        } catch (error) {
            await (error.reason === 'drive' ? open(before.event, before, error) : showStartError(error));
        } finally {
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    };

    // ---------------------------------------------------------------- choose

    const getStartError = ({ reason, needed, free }) => {
        if (reason === 'full' && needed !== undefined) {
            return text('usb_error_full', formatBytes(needed), formatBytes(free ?? 0));
        }

        return ['choice', 'event', 'nothing', 'drive', 'drives_failed', 'read_only', 'full'].includes(reason)
            ? text(reason === 'full' ? 'usb_reason_full' : 'usb_error_' + reason)
            : null;
    };
    const showStartError = async (error) => {
        const words = getStartError(error);
        await (words ? ask(text('usb_error_title'), [words], [['', text('close'), 'plain']]) : showError(error));
    };

    const createCheckbox = (name, number, isOn) => {
        const label = create('label', 'events-check');
        const input = create('input');
        Object.assign(input, { type: 'checkbox', name, checked: isOn && number > 0, disabled: number === 0 });
        const words = create('span');
        words.append(
            create('strong', '', amount('count_' + name, number)),
            create('small', '', text('usb_' + name + '_text'))
        );
        label.append(input, words);

        return { label, input };
    };

    /**
     * The question with the sticks.
     *
     * @param {string} id The event
     * @param {object|null} before An earlier copy with its choice
     * @param {Error|null} problem Why the last try did not start
     */
    const open = async (id, before = null, problem = null) => {
        const event = getEvent(id);
        if (!event?.summary) {
            await showStartError({ reason: 'event' });

            return;
        }
        if (isLooping || ['copying', 'waiting'].includes(copy.state)) {
            card.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            await ask(text('usb_busy_title'), [text('usb_busy_text', copy.name)], [['', text('close'), 'plain']]);

            return;
        }
        const { strips, photos } = event.summary.photos;
        const kinds = {
            strips: createCheckbox('strips', strips, before?.strips ?? true),
            photos: createCheckbox('photos', photos, before?.photos ?? true)
        };
        const what = create('fieldset', 'events-usb__what');
        what.append(create('legend', '', text('usb_what')), kinds.strips.label, kinds.photos.label);
        const where = create('fieldset', 'events-usb__where');
        const list = create('div', 'events-usb__drives');
        const again = createButton(text('usb_look_again'), ' qr-button--plain', () => look(), 'rotate-right');
        where.append(create('legend', '', text('usb_where')), list, again);
        const error = create('p', 'qr-note qr-note--error', problem ? getStartError(problem) : '');
        error.setAttribute('role', 'alert');
        error.hidden = !problem;
        let chosen = null;
        let isOpen = true;
        let timer = null;

        const update = (button) => {
            const hasKind = kinds.strips.input.checked || kinds.photos.input.checked;
            button.disabled = !hasKind || chosen === null;
        };
        const getStartButton = () => list.closest('dialog')?.querySelector('[data-answer="copy"]');
        const refresh = () => {
            const button = getStartButton();
            if (button) {
                update(button);
            }
        };
        const showDrives = ({ drives, reason }) => {
            const free = drives.filter(({ readOnly }) => !readOnly);
            const old = chosen ?? before?.drive ?? null;
            chosen = free.find(({ letter }) => letter === old)?.letter ?? (free.length === 1 ? free[0].letter : null);
            if (drives.length === 0) {
                const known = ['none', 'platform', 'drives_failed'].includes(reason) ? reason : 'none';
                const words = create('p', 'events-usb__none', text('usb_drives_' + known));
                words.prepend(createIcon('plug'), ' ');
                list.replaceChildren(words);
                // A stick that is put in now appears by itself.
                if (known === 'none') {
                    timer = setTimeout(() => look(true), WAIT_MS);
                }
                again.hidden = known === 'platform';

                return;
            }
            list.replaceChildren(
                ...drives.map((drive) => {
                    const label = create('label', 'events-check');
                    const input = create('input');
                    Object.assign(input, {
                        type: 'radio',
                        name: 'drive',
                        value: drive.letter,
                        checked: drive.letter === chosen,
                        disabled: drive.readOnly
                    });
                    input.addEventListener('change', () => {
                        chosen = drive.letter;
                        refresh();
                    });
                    const words = create('span');
                    words.append(
                        create('strong', '', nameDrive(drive)),
                        create(
                            'small',
                            '',
                            drive.readOnly
                                ? text('usb_locked')
                                : text('usb_free', formatBytes(drive.free), formatBytes(drive.total))
                        )
                    );
                    label.append(input, words);

                    return label;
                })
            );
        };
        const look = async (isQuiet = false) => {
            clearTimeout(timer);
            if (!isQuiet) {
                list.replaceChildren(create('p', 'events-usb__none', text('usb_looking')));
                again.disabled = true;
            }
            try {
                const answer = await send('drives');
                if (isOpen) {
                    showDrives(answer);
                }
            } catch (problemOfDrives) {
                if (isOpen) {
                    const isLogin = LOGIN.includes(problemOfDrives.reason);
                    list.replaceChildren(
                        create('p', 'events-usb__none', text(isLogin ? 'login_text' : 'usb_drives_drives_failed')),
                        ...(isLogin ? [getLoginLink()] : [])
                    );
                }
            }
            again.disabled = false;
            refresh();
        };
        what.addEventListener('change', refresh);
        const question = ask(
            text('usb_choose_title', event.name),
            [error, what, where, create('p', 'events-quiet', text('usb_only_adds'))],
            [
                ['', text('cancel'), 'plain'],
                ['copy', text('usb_start'), '', 'copy']
            ],
            { onOpen: refresh }
        );
        look();
        const answer = await question;
        isOpen = false;
        clearTimeout(timer);
        if (answer !== 'copy') {
            return;
        }
        try {
            await start({
                event: id,
                drive: chosen,
                strips: kinds.strips.input.checked ? '1' : '0',
                photos: kinds.photos.input.checked ? '1' : '0'
            });
        } catch (startError) {
            if (['drive', 'read_only', 'full', 'drives_failed'].includes(startError.reason)) {
                await open(
                    id,
                    { drive: chosen, strips: kinds.strips.input.checked, photos: kinds.photos.input.checked },
                    startError
                );
            } else {
                await showStartError(startError);
            }
        }
    };

    /** Picks up a copy from before the page was opened. */
    const load = async () => {
        copy = (await send('status')).copy;
        draw();
        if (['copying', 'waiting'].includes(copy.state)) {
            loop();
        }
    };

    return { open, load, isRunning: () => isLooping };
}
