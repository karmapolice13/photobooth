/* globals createMotionMenu */
/* exported createEventForm */
/*
 * The form of the Events page (admin/events) for a new event, a change, and the repair of a damaged one. Everything is
 * saved together by api/events.php, which checks it again. A small start page always shows what guests will see.
 */
/**
 * @param {object} page What the page shares: element, dialog, settings, pictures, text(), amount(), create(),
 *     createIcon(), createButton(), ask(), openDialog(), run(), request(), showError(), and onClose(id)
 * @returns {{open: Function, isDirty: Function}}
 */
// eslint-disable-next-line no-unused-vars
function createEventForm(page) {
    const { element, dialog, settings, pictures, text, amount, create, createIcon, createButton } = page;
    const { ask, openDialog, run, request, showError, onClose } = page;
    const NORMAL = 'off';
    const KIND_ICONS = { wedding: 'heart', baptism: 'dove', birthday: 'cake-candles', other: 'star' };
    // In the order of the form
    const FIELDS = [
        'name',
        'kind',
        'date',
        'designs',
        'screen',
        'start_page',
        'download',
        'shop_texts',
        'paid',
        'host_line',
        'print_limit',
        'guest_limit',
        'animations'
    ];

    let isOpen = false;
    // The values as in event.json
    let data = null;
    let saved = '';
    let event = null;
    let designs = [];
    let shop = null;
    let parts = {};

    const isDirty = () => isOpen && JSON.stringify(data) !== saved;

    // ---------------------------------------------------------------- parts of the form

    const createCard = (key, ...content) => {
        const card = create('section', 'qr-card events-form__card');
        const title = create('h3', '', text('form_' + key));
        title.id = 'events-form-' + key;
        card.setAttribute('aria-labelledby', title.id);
        card.append(title, ...content);

        return card;
    };

    /** A place for the message of a field, which a screen reader reads at once */
    const createError = (field) => {
        const error = create('p', 'qr-field__error');
        error.id = 'events-' + field + '-error';
        error.hidden = true;
        error.setAttribute('role', 'alert');
        parts[field] = { ...parts[field], error };

        return error;
    };

    const createField = (field, label, attributes, help = '') => {
        const box = create('div', 'qr-field');
        const name = create('label', '', label);
        const input = create('input');
        input.id = 'events-' + field;
        name.htmlFor = input.id;
        Object.entries(attributes).forEach(([key, value]) => input.setAttribute(key, value));
        parts[field] = { ...parts[field], input };
        const error = createError(field);
        input.setAttribute('aria-describedby', error.id);
        box.append(name, input);
        if (help) {
            const words = create('p', '', help);
            words.id = input.id + '-help';
            input.setAttribute('aria-describedby', words.id + ' ' + error.id);
            box.append(words);
        }
        box.append(error);

        return box;
    };

    const setError = (field, message = '') => {
        const { error, input } = parts[field] ?? {};
        if (error) {
            error.textContent = message;
            error.hidden = message === '';
            input?.toggleAttribute('aria-invalid', false);
            if (message) {
                input?.setAttribute('aria-invalid', 'true');
            }
        }
    };

    const createSwitch = (id, label, help, onToggle) => {
        const row = create('div', 'events-switch');
        const words = create('div');
        const title = create('h4', '', label);
        title.id = 'events-switch-' + id;
        const note = create('p', '', help);
        note.id = title.id + '-help';
        const hint = create('p', 'events-switch__hint');
        words.append(title, note, hint);
        const button = create('button', 'qr-switch');
        button.type = 'button';
        button.dataset.switch = id;
        button.setAttribute('role', 'switch');
        button.setAttribute('aria-labelledby', title.id);
        button.setAttribute('aria-describedby', note.id);
        ['track', 'value'].forEach((part) => {
            const span = create('span', 'qr-switch__' + part);
            span.setAttribute('aria-hidden', 'true');
            button.append(span);
        });
        button.addEventListener('click', () => {
            onToggle(button.getAttribute('aria-checked') !== 'true');
            update();
        });
        row.append(words, button);
        const show = (isOn, message = '', isFixed = false) => {
            button.setAttribute('aria-checked', String(isOn));
            button.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');
            button.disabled = isFixed;
            hint.textContent = message;
            hint.hidden = message === '';
        };

        return { row, show, button };
    };

    const createSeasons = (label, isOpenAtStart) => {
        const details = create('details', 'qr-guide events-more');
        details.open = isOpenAtStart;
        const summary = create('summary');
        summary.append(create('h4', '', label));
        details.append(summary);

        return details;
    };

    // ---------------------------------------------------------------- name, kind, and date

    const createBasics = () => {
        const name = createField(
            'name',
            text('name'),
            { type: 'text', maxlength: settings.maxName, autocomplete: 'off' },
            text('name_help')
        );
        const date = createField('date', text('date'), { type: 'date', min: '2020-01-01', max: '2099-12-31' });
        parts.name.input.value = data.name;
        parts.date.input.value = data.date;
        parts.name.input.addEventListener('input', () => change('name', parts.name.input.value));
        parts.date.input.addEventListener('input', () => change('date', parts.date.input.value));
        const kinds = create('fieldset', 'events-kinds');
        kinds.append(create('legend', '', text('kind')));
        settings.kinds.forEach((kind) => {
            const label = create('label', 'events-kind');
            const input = create('input');
            Object.assign(input, { type: 'radio', name: 'kind', value: kind, checked: data.kind === kind });
            input.addEventListener('change', () => change('kind', kind));
            label.append(input, createIcon(KIND_ICONS[kind] ?? 'star'), create('span', '', text('kind_' + kind)));
            kinds.append(label);
        });

        return createCard('basics', name, kinds, date);
    };

    // ---------------------------------------------------------------- strip designs

    const isFull = (design) => design?.data?.sheetMode === 'full-sheet';
    // The printer either cuts every sheet or none.
    const hasMixedPaper = () => {
        const kinds = data.designs.map((id) => designs.find((item) => item.id === id)).filter((item) => item?.data);

        return new Set(kinds.map(isFull)).size > 1;
    };

    const createDesigns = () => {
        const buttons = new Map();
        const createChoice = (id) => {
            const design = designs.find((item) => item.id === id);
            const button = create('button', 'events-design');
            button.type = 'button';
            button.dataset.design = id;
            const words = create('span', 'events-design__words');
            words.append(
                create('strong', '', design?.name ?? text('design_gone')),
                create(
                    'small',
                    '',
                    design?.data
                        ? amount('design_photos', design.data.shotCount) +
                              (isFull(design) ? ', ' + text('design_full') : '')
                        : text('design_broken')
                )
            );
            const number = create('span', 'events-design__number');
            button.append(pictures.createDesign(design, 150), words, number);
            button.addEventListener('click', () => {
                const next = data.designs.includes(id)
                    ? data.designs.filter((item) => item !== id)
                    : [...data.designs, id];
                change('designs', next);
            });
            buttons.set(id, { button, number });

            return button;
        };
        const createGrid = (ids) => {
            const grid = create('div', 'events-designs');
            grid.append(...ids.map(createChoice));

            return grid;
        };
        // What is chosen but gone or broken stays in sight, so staff can take it away.
        const isShown = ({ id, data: content }) => content || data.designs.includes(id);
        const gone = data.designs.filter((id) => !designs.some((design) => design.id === id));
        const own = designs.filter((design) => !design.isSeasonal && isShown(design)).map(({ id }) => id);
        const seasonal = designs.filter((design) => design.isSeasonal && isShown(design)).map(({ id }) => id);
        const content = [create('p', 'events-quiet', text('designs_text')), createError('designs')];
        if (gone.length + own.length > 0) {
            content.push(createGrid([...gone, ...own]));
        } else {
            const none = create('p', 'qr-note', text('designs_none') + ' ');
            const link = create('a', 'qr-link', text('designs_open'));
            link.href = settings.stripsUrl;
            none.append(link);
            content.push(none);
        }
        if (seasonal.length > 0) {
            const isUsed = own.length === 0 || seasonal.some((id) => data.designs.includes(id));
            const details = createSeasons(text('designs_seasonal'), isUsed);
            details.append(createGrid(seasonal));
            content.push(details);
        }
        parts.designs.show = () =>
            buttons.forEach(({ button, number }, id) => {
                const place = data.designs.indexOf(id);
                button.setAttribute('aria-pressed', String(place >= 0));
                number.textContent = place >= 0 ? String(place + 1) : '';
                number.hidden = place < 0;
            });

        return createCard('designs', ...content);
    };

    // ---------------------------------------------------------------- screen

    const createScreens = () => {
        const buttons = new Map();
        const createChoice = (look, name, picture) => {
            const button = create('button', 'events-screen');
            button.type = 'button';
            button.dataset.screen = look;
            button.append(picture, create('span', '', name));
            button.addEventListener('click', () => change('screen', look));
            buttons.set(look, button);

            return button;
        };
        const createLook = ({ look, name, picture }) => {
            const image = create('img');
            Object.assign(image, { src: picture, alt: '', width: 1024, height: 576, loading: 'lazy' });

            return createChoice(look, name, image);
        };
        const createGrid = (...choices) => {
            const grid = create('div', 'events-screens');
            grid.append(...choices);

            return grid;
        };
        const own = shop.own.filter((screen) => screen.data && !screen.reason);
        const isKnown = [...own, ...settings.looks].some(({ look }) => look === data.screen);
        const normal = settings.looks.filter(({ look }) => look === NORMAL);
        const seasonal = settings.looks.filter(({ look }) => look !== NORMAL);
        const details = createSeasons(
            text('screens_seasonal'),
            seasonal.some(({ look }) => look === data.screen)
        );
        details.append(createGrid(...seasonal.map(createLook)));
        const missing = isKnown
            ? []
            : [createChoice(data.screen, text('screen_gone'), create('span', 'screens-view screens-view--broken'))];
        const grid = createGrid(
            ...missing,
            ...normal.map(createLook),
            ...own.map(({ look, name, data: content, urls }) =>
                createChoice(look, name, pictures.createView(content, urls, 'start'))
            )
        );
        const error = createError('screen');
        parts.screen.show = () =>
            buttons.forEach((button, look) => button.setAttribute('aria-pressed', String(look === data.screen)));

        return createCard('screen', create('p', 'events-quiet', text('screen_text')), error, grid, details);
    };

    // ---------------------------------------------------------------- start page

    const createStartPage = () => {
        const { hasStaffPanel, corner } = settings.starts['strip photo'];
        const switches = ['strip', 'photo', 'gallery', 'lock'].map((name) => [
            name,
            createSwitch(
                name,
                text('start_' + name),
                text(name === 'gallery' ? 'gallery_text' : `start_${name}_text`),
                (isOn) => setData('start_page', { ...data.start_page, [name]: isOn })
            )
        ]);
        const getHint = (name) => {
            const { strip, photo, lock } = data.start_page;
            if ((name === 'strip' && strip && !photo) || (name === 'photo' && photo && !strip)) {
                return text('start_only');
            }
            if (name === 'lock' && !hasStaffPanel) {
                return text('start_lock_unused');
            }

            return name === 'lock' && !lock ? text('start_lock_off', text('start_corner_' + corner)) : '';
        };
        const download = createSwitch('download', text('download'), text('download_text'), (isOn) =>
            setData('download', isOn)
        );
        const link = create('a', 'qr-link', text('download_open'));
        link.href = settings.downloadUrl;
        const downloadError = createError('download');
        download.row.firstElementChild.append(link, downloadError);

        const shopTexts = createSwitch('shop_texts', text('shop_texts'), text('shop_texts_text'), (isOn) =>
            setData('shop_texts', isOn)
        );
        const paid = createSwitch('paid', text('paid'), text('paid_text'), (isOn) => setData('paid', isOn));
        let hostText = data.host_line || text('host_line_example');
        const host = createSwitch('host', text('host_line'), text('host_line_text'), (isOn) => {
            setData('host_line', isOn ? hostText : '');
            parts.hasHostLine = isOn;
        });
        const hostField = createField('host_line', text('host_line_words'), {
            type: 'text',
            maxlength: settings.maxHostLine,
            autocomplete: 'off'
        });
        parts.hasHostLine = data.host_line !== '';
        parts.host_line.input.value = hostText;
        parts.host_line.input.addEventListener('input', () => {
            hostText = parts.host_line.input.value;
            change('host_line', hostText);
        });
        const startError = createError('start_page');
        parts.start_page.show = () => {
            switches.forEach(([name, item]) => {
                const hint = getHint(name);
                item.show(data.start_page[name], hint, hint !== '' && hint === text('start_only'));
            });
            const canTurnOn = settings.canDownload || data.download;
            download.show(data.download, canTurnOn ? '' : text('download_not_ready'), !canTurnOn);
            link.hidden = settings.canDownload;
            shopTexts.show(data.shop_texts);
            paid.row.hidden = !settings.hasCash && !data.paid;
            paid.show(data.paid, settings.hasCash ? '' : text('paid_off'));
            host.show(parts.hasHostLine);
            hostField.hidden = !parts.hasHostLine;
        };

        return createCard(
            'start',
            startError,
            ...switches.map(([, { row }]) => row),
            download.row,
            shopTexts.row,
            paid.row,
            host.row,
            hostField
        );
    };

    // ---------------------------------------------------------------- limits

    const createLimits = () => {
        const fields = ['print_limit', 'guest_limit'].map((name) => {
            const field = createField(
                name,
                text(name),
                { type: 'number', inputmode: 'numeric', min: 0, max: settings.maxLimit, step: 1 },
                text(name + '_text')
            );
            const { input } = parts[name];
            input.value = data[name];
            input.addEventListener('input', () => {
                const value = Number(input.value);
                const isRight =
                    input.value.trim() !== '' && Number.isInteger(value) && value >= 0 && value <= settings.maxLimit;
                change(name, isRight ? value : null);
            });

            return field;
        });
        const columns = create('div', 'events-form__pair');
        columns.append(...fields);

        return createCard('limits', create('p', 'events-quiet', text('limits_text')), columns);
    };

    // ---------------------------------------------------------------- animations

    const createAnimations = () => {
        const hasOwn = () => Object.keys(data.animations).length > 0;
        const getMotion = () => ({ ...shop.motion, ...data.animations });
        let last = getMotion();
        const own = createSwitch('animations', text('animations_own'), text('animations_own_text'), (isOn) =>
            setData('animations', isOn ? last : {})
        );
        const box = create('div', 'motion-menu');
        const menu = createMotionMenu({
            element: box,
            dialog,
            settings,
            // Here, nothing is saved before the whole event is.
            text: (key, ...values) => text(key === 'anim_each_text' ? 'animations_each_text' : key, ...values),
            create,
            createButton,
            createView: pictures.createView,
            openDialog,
            save: ({ name, value }) => {
                last =
                    name === 'motion_set'
                        ? { ...settings.motionSets[value] }
                        : { ...getMotion(), [name.replace('motion_', '')]: value };
                change('animations', last);
            }
        });
        const error = createError('animations');
        parts.animations.show = () => {
            own.show(hasOwn());
            box.hidden = !hasOwn();
            if (hasOwn()) {
                menu.show({ ...shop, today: data.screen, motion: getMotion() });
            }
        };

        return createCard('animations', error, own.row, box);
    };

    // ---------------------------------------------------------------- changes

    const setData = (field, value) => {
        data = { ...data, [field]: value };
        setError(field);
    };
    const change = (field, value) => {
        setData(field, value);
        update();
    };

    const update = () => {
        ['designs', 'screen', 'start_page', 'animations'].forEach((field) => parts[field].show());
        parts.preview.replaceChildren(pictures.createStart(data, shop.own));
        const dirty = isDirty();
        parts.save.classList.toggle('isDirty', dirty);
        const words = dirty ? text('not_saved') : '';
        if (parts.state.textContent !== words) {
            parts.state.textContent = words;
        }
    };

    /** The first field with a problem gets the focus. */
    const showProblems = (problems) => {
        FIELDS.forEach((field) => setError(field));
        problems.forEach(([field, message]) => setError(field, message));
        const first = parts[problems[0]?.[0]];
        if (first) {
            (first.input ?? first.error).scrollIntoView({ block: 'center' });
            first.input?.focus({ preventScroll: true });
        }
    };

    const findProblems = () => {
        const problems = [];
        if (data.name.trim() === '') {
            problems.push(['name', text('error_name')]);
        }
        if (!/^\d{4}-\d{2}-\d{2}$/.test(data.date)) {
            problems.push(['date', text('error_date')]);
        }
        if (data.designs.length === 0) {
            problems.push(['designs', text('error_designs')]);
        } else if (hasMixedPaper()) {
            problems.push(['designs', text('error_mixed_paper')]);
        }
        if (parts.hasHostLine && data.host_line.trim() === '') {
            problems.push(['host_line', text('error_host_line')]);
        }
        ['print_limit', 'guest_limit'].forEach((field) => {
            if (data[field] === null) {
                problems.push([field, text('error_limit', settings.maxLimit.toLocaleString())]);
            }
        });

        return problems;
    };

    // ---------------------------------------------------------------- save and close

    const getServerProblem = ({ reason, field }) => {
        if (!FIELDS.includes(field)) {
            return null;
        }
        if (reason === 'mixed_paper') {
            return ['designs', text('error_mixed_paper')];
        }
        const own = { name: 'name', date: 'date', designs: 'designs', host_line: 'host_line' }[field];
        const known = {
            unknown: field === 'screen' ? 'screen_gone_text' : 'designs_gone_text',
            start_empty: 'error_start',
            download_not_ready: 'download_not_ready',
            too_long: 'error_too_long'
        }[reason];
        if (field.endsWith('_limit')) {
            return [field, text('error_limit', settings.maxLimit.toLocaleString())];
        }

        return [field, text(known ?? (own ? 'error_' + own : 'error_field'))];
    };

    const save = async (button) => {
        const problems = findProblems();
        showProblems(problems);
        if (problems.length > 0) {
            return;
        }
        await run(button, async () => {
            try {
                const answer = await request('events.php', {
                    action: 'save',
                    id: event?.id ?? '',
                    token: event?.token ?? '',
                    data: JSON.stringify({ version: 1, ...data })
                });
                close(answer);
            } catch (error) {
                if (error.reason === 'stale' || error.reason === 'not_found') {
                    const key = error.reason === 'stale' ? 'stale' : 'gone';
                    const choice = await ask(
                        text(key + '_title'),
                        [text(key + '_text')],
                        [
                            ['', text('stay'), 'plain'],
                            ['back', text('back_to_list')]
                        ]
                    );
                    if (choice === 'back') {
                        close(null);
                    }

                    return;
                }
                const problem = getServerProblem(error);
                if (!problem) {
                    throw error;
                }
                showProblems([problem]);
            }
        });
    };

    const close = (answer) => {
        const id = answer?.saved ?? event?.id ?? null;
        isOpen = false;
        element.hidden = true;
        element.replaceChildren();
        parts = {};
        onClose(answer, id);
    };

    const leave = async () => {
        if (isDirty()) {
            const choice = await ask(
                text('leave_title'),
                [text('leave_text')],
                [
                    ['', text('stay'), 'plain'],
                    ['leave', text('leave'), 'danger']
                ]
            );
            if (choice !== 'leave') {
                return;
            }
        }
        close(null);
    };

    // ---------------------------------------------------------------- open

    /**
     * @param {object|null} source The event to change or to repair, or null for a new one
     * @param {object} defaults Values for a new event from api/events.php
     */
    const open = async (source, defaults) => {
        // Both can change on other pages, so they are read each time.
        const [strips, screens] = await Promise.all([request('strips.php?action=list'), request('screens.php')]).catch(
            async (error) => {
                await showError(error);

                return [];
            }
        );
        if (!strips || !screens) {
            return;
        }
        designs = strips.designs;
        shop = screens;
        event = source;
        const isNew = source === null;
        const isRepair = Boolean(source?.reason);
        const values = isNew || isRepair ? { ...defaults, host_line: text('host_line_example') } : source;
        data = structuredClone(Object.fromEntries(FIELDS.map((field) => [field, values[field]])));
        saved = isRepair ? '' : JSON.stringify(data);
        parts = {};
        isOpen = true;

        const form = create('form', 'events-form');
        form.noValidate = true;
        const heading = isRepair ? 'repair_title' : 'edit_title';
        const title = create('h2', '', isNew ? text('new') : text(heading, source.name));
        title.tabIndex = -1;
        const notes = [];
        if (isRepair) {
            notes.push(create('p', 'qr-note', text('repair_text')));
        }
        if (source?.running) {
            const note = create('p', 'qr-note', ' ' + text('edit_running'));
            note.prepend(createIcon('circle-info'));
            notes.push(note);
        }
        const fields = create('div', 'events-form__fields');
        const side = create('aside', 'events-form__side');
        const preview = create('div');
        side.append(preview);
        fields.append(
            createBasics(),
            createDesigns(),
            createScreens(),
            createStartPage(),
            createLimits(),
            createAnimations()
        );
        const columns = create('div', 'events-form__columns');
        columns.append(side, fields);
        const bar = create('div', 'events-form__bar');
        const state = create('p');
        state.setAttribute('role', 'status');
        const saveButton = create('button', 'qr-button');
        saveButton.type = 'submit';
        saveButton.append(createIcon('check'), ' ', text('save'));
        bar.append(state, createButton(text('cancel'), ' qr-button--plain', leave), saveButton);
        form.append(title, ...notes, columns, bar);
        form.addEventListener('submit', (submit) => {
            submit.preventDefault();
            save(saveButton);
        });
        Object.assign(parts, { preview, state, save: saveButton });
        element.replaceChildren(form);
        element.hidden = false;
        update();
        form.closest('main')?.scrollTo(0, 0);
        title.focus({ preventScroll: true });
    };

    addEventListener('beforeunload', (unload) => {
        if (isDirty()) {
            unload.preventDefault();
        }
    });

    return { open, isDirty };
}
