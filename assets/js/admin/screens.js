/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast createMotionMenu createStartMenu */
/*
 * The Booth Screens page (admin/screens). Staff choose the look of the guest screens, turn animations on or off, and
 * make, upload, download, and change their own screens. api/screens.php checks and saves everything and says which
 * look is shown today.
 *
 * motion-menu.js has the animation menu below the switch, and start-menu.js the switches of the start page.
 *
 * Own screens are shown as small copies of the guest screens, drawn from the content of their screen.json.
 */
$(function () {
    const root = document.getElementById('screens');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/screens.php';
    const NORMAL = 'off';

    const byId = (id) => document.getElementById('screens-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            // The same words as on the Strip Designs page
            settings.texts['screens:' + key] ?? settings.texts['strips:' + key] ?? key
        );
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
    // 2024 has a February 29.
    const formatDay = (day) =>
        new Date('2024-' + day + 'T12:00:00Z').toLocaleDateString([], {
            day: 'numeric',
            month: 'long',
            timeZone: 'UTC'
        });

    const byDate = byId('by-date');
    const animations = byId('animations');
    const random = byId('random');
    const showSwitch = (element, isOn) => {
        element.disabled = false;
        element.setAttribute('aria-checked', String(isOn));
        element.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');
    };
    const dialog = byId('dialog');
    const readCard = (card, group) => ({
        card,
        look: card.dataset.look,
        group,
        name: card.querySelector('.screens-card__name').textContent,
        button: card.querySelector('.screens-card__choose'),
        marks: card.querySelector('.screens-card__marks')
    });
    const appCards = [...root.querySelectorAll('[data-look]')].map((card) =>
        readCard(card, card.closest('[data-group]').dataset.group)
    );
    let ownCards = [];
    let state = null;

    class RequestError extends Error {
        constructor(reason, message = '', detail = '') {
            super(message);
            this.reason = reason;
            // The file, the field, or the contrast that is the problem
            this.detail = detail;
        }
    }

    const createBody = (fields) => {
        const body = new FormData();
        Object.entries({ ...fields, [csrf.key]: csrf.token }).forEach(([key, value]) => body.append(key, value));

        return body;
    };

    const request = async (fields = null, isRepeated = false) => {
        let response;
        try {
            response = await fetch(API, {
                method: fields ? 'POST' : 'GET',
                body: fields ? createBody(fields) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                // A file with many pictures takes a while.
                signal: AbortSignal.timeout(fields?.file ? 180000 : 30000)
            });
        } catch (error) {
            throw new RequestError('offline', String(error));
        }
        const answer = await response.json().catch(() => null);
        if (response.ok && answer) {
            return answer;
        }
        // The login may have changed the token. Nothing was saved yet, so it is safe to send it again.
        if (answer?.reason === 'csrf' && !isRepeated && (await photoboothTools.refreshCsrfToken())) {
            return request(fields, true);
        }
        // PHP can refuse a request that is too large by itself, with a web page.
        const reason = answer?.reason ?? (response.status === 413 ? 'upload_limit' : 'server');
        throw new RequestError(reason, answer?.error ?? 'HTTP ' + response.status, answer?.detail);
    };

    const openDialog = (title, content, buttons) => {
        const heading = create('h2', '', title);
        heading.id = 'screens-dialog-title';
        const bar = create('div', 'qr-dialog__buttons');
        bar.append(
            createButton(text('close'), ' qr-button--plain', () => dialog.close()),
            ...buttons
        );
        dialog.classList.remove('screens__dialog--form', 'screens__dialog--views', 'screens__dialog--visit');
        dialog.replaceChildren(heading, ...content, bar);
        if (!dialog.open) {
            dialog.showModal();
        }
        bar.lastElementChild.focus({ preventScroll: true });
        dialog.scrollTop = 0;
    };

    const showError = (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Booth screens: ' + reason, error.message);
        if (reason === 'login' || reason === 'csrf') {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            openDialog(text('login_title'), [create('p', '', text('login_text'))], [link]);

            return;
        }
        openDialog(text('error_title'), [create('p', '', getErrorText(error))], []);
    };
    const has = (key) =>
        settings.texts['screens:' + key] !== undefined || settings.texts['strips:' + key] !== undefined;
    const getErrorText = ({ reason, detail = '' }, file = null) => {
        if (reason === 'upload_limit') {
            return text('refused_upload_limit') + ' ' + text('upload_limit', getLimit(file) / 1048576);
        }
        if (detail === 'strip.json') {
            return text('refused_strip');
        }
        const key = ['refused_' + reason, reason, 'error_' + reason].find(has) ?? 'error_server';

        return text(key, detail);
    };

    // The normal screens cannot be chosen while the date decides, because they are always used between the seasons.
    // Own screens need a season for this, and broken ones cannot be used at all.
    const canChoose = ({ look, group, screen = null }) =>
        state !== null && !screen?.reason && !(state.season === 'auto' && (look === NORMAL || group === null));
    const isChosen = ({ look, group }) => (state.season === 'auto' ? state.looks[group] : state.season) === look;
    /*
     * "Randomize theme": the theme is the one of the chosen screen, or with dates each season on its days. The server
     * says which screens of a theme can be used.
     */
    const isMixable = (theme) => (state.random.screens[theme] ?? []).length > 1;
    const isMixing = () => state.random.on && isMixable(state.random.theme) && !state.isCameraBehind;
    const isInMix = ({ look, group }) =>
        state.random.on &&
        (state.season === 'auto' || group === state.random.theme) &&
        isMixable(group) &&
        state.random.screens[group].includes(look);
    // Why there is nothing to mix, or an empty text
    const getRandomProblem = () => {
        const themes = Object.keys(state.random.screens);
        if (state.season === 'auto' ? themes.some(isMixable) : isMixable(state.random.theme)) {
            return '';
        }
        const isOwn = state.own.some(({ look, season, reason }) => look === state.season && !season && !reason);
        if (state.season === NORMAL || isOwn) {
            return text(isOwn ? 'random_no_theme' : 'random_normal');
        }

        return text('random_one');
    };
    const getMarks = (item) => {
        if (item.screen?.reason) {
            return [['triangle-exclamation', 'broken']];
        }
        const isToday = state.today === item.look;
        if (isInMix(item)) {
            return [
                ['shuffle', 'random'],
                ...(isToday ? [['display', 'random_now']] : []),
                ...(isChosen(item) ? [['check', 'random_chosen']] : [])
            ];
        }
        if (state.season !== 'auto') {
            return isChosen(item) ? [['check', 'active']] : [];
        }
        const marks = [];
        if (item.look === NORMAL) {
            marks.push(['calendar', 'outside']);
        } else if (isChosen(item)) {
            marks.push(['check', 'season']);
        }

        return isToday ? [...marks, ['display', 'today']] : marks;
    };

    const getName = (look) => state.own.find((screen) => screen.look === look)?.name ?? text('name_' + look);

    const show = () => {
        const isAuto = state.season === 'auto';
        byId('today').textContent = text('now_title', getName(state.today));
        byId('mode').textContent = text(isAuto ? 'by_date_on' : 'by_date_off');
        const problem = getRandomProblem();
        random.disabled = problem !== '';
        random.checked = state.random.on && problem === '';
        byId('random-text').textContent = problem || text('random_text');
        if (isMixing()) {
            const { theme, screens } = state.random;
            byId('today').textContent = text('random_title', text(theme), screens[theme].length, getName(state.today));
            byId('mode').textContent = text('random_when') + (isAuto ? ' ' + text('random_by_date') : '');
        } else if (random.checked && isAuto && !state.isCameraBehind) {
            byId('mode').textContent += ' ' + text('random_later');
        }
        byId('camera').hidden = !state.isCameraBehind || state.season === NORMAL;
        showSwitch(byDate, isAuto);
        showSwitch(animations, state.animations);
        startMenu.show(state);
        motionMenu.show(state);
        root.classList.toggle('screens--by-date', isAuto);
        root.querySelectorAll('[data-dates]').forEach((element) => {
            const dates = state.dates[element.dataset.dates] ?? [];
            element.hidden = !isAuto;
            element.textContent =
                dates.map(({ from, to }) => text('dates', formatDay(from), formatDay(to))).join(', ') ||
                text('no_dates');
        });
        root.querySelectorAll('[data-action]').forEach((button) => {
            button.disabled = false;
        });
        ownCards = state.own.map(createOwnCard);
        byId('own-cards').replaceChildren(...ownCards.map(({ card }) => card));
        byId('own-cards').hidden = ownCards.length === 0;
        [...appCards, ...ownCards].forEach((item) => {
            item.button.disabled = !canChoose(item);
            item.button.setAttribute('aria-pressed', String(canChoose(item) && isChosen(item)));
            item.marks.replaceChildren(
                ...getMarks(item).map(([icon, key]) => {
                    const mark = create('span', 'screens-card__mark');
                    mark.append(createIcon(icon), ' ' + text('mark_' + key));

                    return mark;
                })
            );
        });
    };

    const save = async (fields, message) => {
        if (root.classList.contains('is-busy')) {
            return false;
        }
        root.classList.add('is-busy');
        try {
            state = await request(fields);
            show();
            openToast(message, 'isSuccess', 5000);

            return true;
        } catch (error) {
            if (['changed', 'stale', 'not_found'].includes(error.reason)) {
                await load();
            }
            showError(error);

            return false;
        } finally {
            root.classList.remove('is-busy');
        }
    };

    const load = async () => {
        try {
            state = await request();
            show();
        } catch (error) {
            showError(error);
        }
    };

    const choose = ({ look, group }) => {
        const isAuto = state.season === 'auto';
        let message = isAuto ? text('saved_season', getName(look), text(group)) : text('saved');
        if (state.random.on && isMixable(group)) {
            // The chosen screen is kept for later, or the theme changes.
            message =
                isAuto || group === state.random.theme
                    ? text('random_saved_chosen', getName(look))
                    : text('random_saved_theme', text(group));
        }

        return save({ name: isAuto ? 'season_' + group : 'season', value: look }, message);
    };

    // ---------------------------------------------------------------- pictures of own screens

    const SCREENS = ['start', 'menu', 'result'];
    const COLORS = [
        ['background', 'color_background'],
        ['text', 'color_text'],
        ['button', 'button_background'],
        ['buttonText', 'button_text']
    ];
    const createPicture = (url, className) => {
        const picture = create('img', className);
        picture.alt = '';
        picture.src = url;

        return picture;
    };
    /**
     * A guest screen in small. The places are those of the booth on a screen of 1920 x 1080 px.
     * @param {object} data Content of screen.json
     * @param {object} urls Address of each picture in it
     * @param {string} which start, menu, or result
     * @returns {HTMLElement} Drawn with nothing but the checked colors and pictures
     */
    const createView = (data, urls, which) => {
        const view = create('div', 'screens-view screens-view--' + which);
        view.setAttribute('aria-hidden', 'true');
        COLORS.forEach(([name]) => view.style.setProperty('--view-' + name.toLowerCase(), data.colors[name]));
        const picture = data.pictures?.[which];
        if (picture) {
            view.append(createPicture(urls[picture], 'screens-view__picture'));
        }
        const box = (name, content = '') => create('span', 'screens-view__' + name, content);
        if (which === 'start') {
            view.append(...data.layers.map((layer) => createPicture(urls[layer.picture], 'screens-view__picture')));
            const group = create('div', 'screens-view__start');
            const logo = createPicture(settings.logos[data.logo] ?? settings.logos.original, 'screens-view__logo');
            logo.classList.toggle('screens-view__logo--hidden', data.logo === 'none');
            logo.classList.toggle('screens-view__logo--original', data.logo === 'original');
            logo.classList.toggle('screens-view__logo--card', needsCard(data));
            const button = box('button');
            button.append(createIcon('camera'), ' ', settings.startLabel);
            group.append(logo, button);
            view.append(group);
        } else if (which === 'menu') {
            view.append(box('title', settings.menuLabel), box('card'), box('card'), box('card'));
        } else {
            view.append(box('strip'), box('button', settings.printLabel));
        }

        return view;
    };

    const getLight = (color) =>
        [0.2126, 0.7152, 0.0722].reduce((sum, share, index) => {
            const value = parseInt(color.slice(1 + 2 * index, 3 + 2 * index), 16) / 255;

            return sum + share * (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
        }, 0);
    // As ScreenDesignService::getContrast(), which decides
    const getContrast = (first, second) => {
        const [dark, light] = [getLight(first), getLight(second)].sort((a, b) => a - b);

        return (light + 0.05) / (dark + 0.05);
    };
    // As ScreenDesignService::getStyle()
    const needsCard = ({ logo, pictures, colors }) =>
        logo === 'original' && !pictures?.start && getContrast(colors.background, '#ffffff') > settings.minContrast;
    const getWarnings = ({ colors, logo, pictures }) => {
        const warnings = [];
        [
            ['contrast_text', colors.text, colors.background],
            ['contrast_button', colors.buttonText, colors.button]
        ].forEach(([key, front, back]) => {
            const contrast = Math.floor(getContrast(front, back) * 10) / 10;
            if (contrast < settings.minContrast) {
                warnings.push([text(key, contrast.toFixed(1)), true]);
            }
        });
        if (logo.startsWith('cream') && !pictures?.start && getContrast(colors.background, '#efe8d3') < 3) {
            warnings.push([text('logo_hidden'), false]);
        }

        return warnings;
    };

    // ---------------------------------------------------------------- own screens

    const createOwnCard = (screen) => {
        const { look, name, data, urls, season, reason } = screen;
        const card = create('li', 'screens-card');
        card.dataset.look = look;
        const button = create('button', 'screens-card__choose');
        button.type = 'button';
        button.append(
            data ? createView(data, urls, 'start') : create('div', 'screens-view screens-view--broken'),
            create('span', 'screens-card__name', name),
            create('span', 'screens-card__marks')
        );
        card.append(button);
        const item = { ...readCard(card, season), screen };
        if (!reason && season === null && state.season === 'auto') {
            card.append(create('p', 'screens-card__note', text('no_season_note')));
        }
        const tools = create('div', 'screens-card__tools');
        const isUsed = !reason && isChosen(item);
        [
            isUsed ? ['release', 'power-off', () => release(item)] : null,
            data ? ['view_large', 'magnifying-glass-plus', () => showLarge(item)] : null,
            data ? ['edit', 'pen', () => edit({ screen })] : null,
            data ? ['download', 'download', () => download(screen.id, false)] : null,
            data ? ['copy', 'copy', () => copy(screen.id, false, name)] : null,
            ['delete', 'trash', () => askDelete(screen)]
        ]
            .filter(Boolean)
            .forEach(([key, icon, job]) => {
                const tool = createButton(text(key), ' qr-button--plain', job, icon);
                tool.dataset.tool = key;
                tool.setAttribute('aria-label', text(key) + ': ' + name);
                tools.append(tool);
            });
        card.append(tools);
        item.button.addEventListener('click', () => !isChosen(item) && choose(item));

        return item;
    };

    // The normal screens, or the first look of the season
    const release = ({ group }) => {
        const isAuto = state.season === 'auto';
        const first = appCards.find((item) => item.group === group)?.look;

        return save({ name: isAuto ? 'season_' + group : 'season', value: isAuto ? first : NORMAL }, text('saved'));
    };

    const showLarge = (item) => {
        let content;
        if (item.screen) {
            const { data, urls } = item.screen;
            content = SCREENS.map((name) => {
                const figure = create('figure');
                figure.append(createView(data, urls, name), create('figcaption', '', text('screen_' + name)));

                return figure;
            });
        } else {
            const picture = item.card.querySelector('img').cloneNode();
            picture.alt = item.name;
            content = [picture];
        }
        const label = state?.season === 'auto' && item.group ? text('use_for', text(item.group)) : text('use');
        const use = createButton(label, '', () => {
            dialog.close();
            choose(item);
        });
        openDialog(item.name, content, canChoose(item) && !isChosen(item) ? [use] : []);
        dialog.classList.toggle('screens__dialog--views', item.screen !== undefined);
    };

    const download = async (id, isApp) => {
        const query = new URLSearchParams({ action: 'download', id, app: isApp ? '1' : '' });
        try {
            const response = await fetch(API + '?' + query, { cache: 'no-store', credentials: 'same-origin' });
            if (!response.ok) {
                const answer = await response.json().catch(() => null);
                throw new RequestError(answer?.reason ?? 'server', answer?.error, answer?.detail);
            }
            const link = create('a');
            link.href = URL.createObjectURL(await response.blob());
            link.download = 'screen-' + id + '.zip';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            openToast(text('downloaded', link.download), 'isSuccess', 5000);
        } catch (error) {
            showError(error instanceof RequestError ? error : new RequestError('offline', String(error)));
        }
    };

    const showCard = (id) =>
        ownCards.find(({ screen }) => screen.id === id)?.card.scrollIntoView({ block: 'center', behavior: 'smooth' });

    const copy = async (id, isApp, name) => {
        if (await save({ action: 'copy', id, app: isApp ? '1' : '' }, text('copied', name))) {
            showCard(state.saved);
        }
    };

    const askDelete = ({ id, name, token }) => {
        const button = createButton(text('delete'), ' qr-button--danger', () => {
            dialog.close();
            save({ action: 'delete', id, token }, text('deleted'));
        });
        openDialog(text('delete_title', name), [create('p', '', text('delete_text'))], [button]);
    };

    // ---------------------------------------------------------------- files

    const fileInput = byId('file');
    const isPackage = (file) => /\.zip$/i.test(file?.name ?? '');
    const getLimit = (file) => (isPackage(file) ? settings.maxPackageBytes : settings.maxBytes);
    let onFile = null;
    const chooseFile = (accept, job) => {
        onFile = job;
        fileInput.accept = accept;
        fileInput.value = '';
        fileInput.click();
    };
    fileInput.addEventListener('change', () => fileInput.files[0] && onFile?.(fileInput.files[0]));

    const sendFile = (file, fields) => {
        if (file.size > getLimit(file)) {
            throw new RequestError('upload_limit');
        }

        return request({ ...fields, file });
    };

    const uploadPackage = async (file) => {
        if (root.classList.contains('is-busy')) {
            return;
        }
        root.classList.add('is-busy');
        const waiting = create('p', '', text('uploading'));
        waiting.setAttribute('role', 'status');
        const bar = create('progress');
        openDialog(file.name, [waiting, bar], []);
        // The pictures arrive in any case, but nothing is saved without the next question.
        let isCanceled = false;
        dialog.addEventListener('close', () => (isCanceled = true), { once: true });
        try {
            if (!isPackage(file)) {
                throw new RequestError('package_type');
            }
            const answer = await sendFile(file, { action: 'package' });
            if (!isCanceled) {
                edit({ found: answer.package });
            }
        } catch (error) {
            if (['login', 'csrf', 'offline', 'server'].includes(error.reason ?? 'server')) {
                showError(error);
            } else if (!isCanceled) {
                openDialog(text('refused_file_title'), [create('p', '', getErrorText(error, file))], []);
            }
        } finally {
            root.classList.remove('is-busy');
        }
    };

    // ---------------------------------------------------------------- make, change, and upload a screen

    /**
     * Opens the form for one screen. Everything is saved together, so guests never see half of a change.
     * @param {object} source screen: a saved one. found: from an uploaded file. Nothing for a new one.
     */
    const edit = ({ screen = null, found = null }) => {
        const data = structuredClone(
            found?.data ??
                screen?.data ?? {
                    schemaVersion: 1,
                    name: '',
                    colors: { background: '#efe8d3', text: '#4c371c', button: '#3d4a00', buttonText: '#ffffff' },
                    logo: 'original',
                    layers: []
                }
        );
        data.pictures ??= {};
        const urls = { ...(found?.urls ?? screen?.urls) };
        const existing = found?.existing ?? null;
        const isReplaceable = existing !== null && !existing.isApp;
        let choice = isReplaceable ? '' : 'new';
        let which = 'start';
        let isSending = false;

        const field = (label, control, className = 'qr-field') => {
            const row = create('div', className);
            const title = create('label', '', label);
            control.id ||= 'screens-field-' + label.replace(/\W+/g, '-').toLowerCase();
            title.htmlFor = control.id;
            row.append(title, control);

            return row;
        };
        const createSelect = (options, value, onChange) => {
            const select = create('select');
            select.append(...options.map(([key, label]) => new Option(label, key, false, key === value)));
            select.addEventListener('change', () => {
                onChange(select.value);
                update();
            });

            return select;
        };

        const view = create('div', 'screens-form__view');
        const tabs = create('div', 'screens-form__tabs');
        tabs.append(
            ...SCREENS.map((name) => {
                const tab = createButton(text('screen_' + name), ' qr-button--plain', () => {
                    which = name;
                    update();
                });
                tab.dataset.screen = name;

                return tab;
            })
        );
        const notes = create('div', 'screens-form__notes');
        notes.setAttribute('role', 'status');
        const message = create('p', 'qr-note qr-note--error');
        message.setAttribute('role', 'alert');
        message.hidden = true;
        const showMessage = (words) => {
            message.textContent = words;
            message.hidden = words === '';
            if (words) {
                message.scrollIntoView({ block: 'nearest' });
            }
        };

        const name = create('input');
        Object.assign(name, { type: 'text', maxLength: 40, autocomplete: 'off', value: found?.newName ?? data.name });
        name.addEventListener('input', () => update());
        const nameRow = field(text(existing ? 'package_new_name' : 'name'), name);

        const colors = create('div', 'screens-form__colors');
        colors.append(
            ...COLORS.map(([key, label]) => {
                const input = create('input');
                Object.assign(input, { type: 'color', value: data.colors[key] });
                input.dataset.color = key;
                input.addEventListener('input', () => {
                    data.colors[key] = input.value;
                    update();
                });

                return field(text(label), input);
            })
        );

        const choosePicture = (isLayer, use) =>
            chooseFile(isLayer ? 'image/png,.png' : 'image/png,image/jpeg,.png,.jpg,.jpeg', async (file) => {
                isSending = true;
                showMessage('');
                update();
                try {
                    const { picture } = await sendFile(file, { action: 'picture', layer: isLayer ? '1' : '' });
                    urls[picture.name] = picture.url;
                    use(picture.name);
                } catch (error) {
                    showMessage(getErrorText(error, file));
                } finally {
                    isSending = false;
                    update();
                }
            });
        const pictures = create('ul', 'screens-form__files');
        const layers = create('ul', 'screens-form__files');
        const createFile = (label, picture, ...controls) => {
            const row = create('li');
            const thumb = create('span', 'screens-form__thumb');
            thumb.style.setProperty('--view-background', data.colors.background);
            if (picture) {
                thumb.append(createPicture(urls[picture], ''));
            }
            const words = create('span', 'screens-form__file', label);
            row.append(thumb, words, ...controls);

            return row;
        };
        const showFiles = () => {
            pictures.replaceChildren(
                ...SCREENS.map((key) => {
                    const picture = data.pictures[key];
                    const set = (value) => {
                        if (value) {
                            data.pictures[key] = value;
                        } else {
                            delete data.pictures[key];
                        }
                        which = key;
                    };
                    const label = text('screen_' + key);
                    const pick = createButton(
                        text('picture_choose'),
                        ' qr-button--plain',
                        () => choosePicture(false, set),
                        'image'
                    );
                    pick.setAttribute('aria-label', text('picture_choose') + ': ' + label);
                    const remove = createButton(text('picture_remove'), ' qr-button--plain', () => {
                        set(null);
                        update();
                    });
                    remove.setAttribute('aria-label', text('picture_remove') + ': ' + label);
                    const row = createFile(label, picture, pick, ...(picture ? [remove] : []));
                    if (!picture) {
                        row.querySelector('.screens-form__file').append(create('small', '', text('no_picture')));
                    }

                    return row;
                })
            );
            layers.replaceChildren(
                ...data.layers.map((layer, index) => {
                    const label = String(index + 1);
                    const motion = createSelect(
                        settings.motions.map((value) => [value, text('motion_' + value)]),
                        layer.motion,
                        (value) => (layer.motion = value)
                    );
                    motion.className = 'adminField';
                    motion.setAttribute('aria-label', text('layers') + ' ' + label);
                    const remove = createButton(text('picture_remove'), ' qr-button--plain', () => {
                        data.layers.splice(index, 1);
                        update();
                    });
                    remove.setAttribute('aria-label', text('picture_remove') + ': ' + text('layers') + ' ' + label);

                    return createFile(label, layer.picture, motion, remove);
                })
            );
            add.hidden = data.layers.length >= settings.maxLayers;
        };
        const add = createButton(
            text('add_layer'),
            ' qr-button--plain',
            () =>
                choosePicture(true, (picture) => {
                    data.layers.push({ picture, motion: 'none' });
                    which = 'start';
                }),
            'plus'
        );

        const choices = create('fieldset', 'screens-form__choices');
        if (isReplaceable) {
            choices.append(create('legend', '', text('package_exists')));
            [
                ['replace', text('package_choice_replace', existing.name)],
                ['new', text('package_choice_new')]
            ].forEach(([value, label]) => {
                const input = create('input');
                Object.assign(input, { type: 'radio', name: 'screens-package', value });
                input.addEventListener('change', () => {
                    choice = value;
                    update();
                });
                const row = create('label');
                row.append(input, create('span', '', label));
                choices.append(row);
            });
        } else if (existing) {
            choices.append(create('p', '', text('package_seasonal', text('name_' + existing.id))));
        }
        const kept = create('p', 'screens-form__hint', text('old_kept'));

        const part = (title, ...content) => {
            const section = create('section');
            section.append(create('h3', '', title), ...content);

            return section;
        };
        const form = create('div', 'screens-form');
        const left = create('div', 'screens-form__left');
        left.append(tabs, view, notes);
        const right = create('div', 'screens-form__right');
        right.append(
            ...(existing ? [choices] : []),
            nameRow,
            field(
                text('season'),
                createSelect(
                    [['', text('season_none')], ...Object.keys(state.looks).map((key) => [key, text(key)])],
                    data.season ?? '',
                    (value) => {
                        delete data.season;
                        if (value) {
                            data.season = value;
                        }
                    }
                )
            ),
            part(text('colors'), colors),
            field(
                text('logo'),
                createSelect(
                    Object.keys(settings.logos).map((key) => [key, text('logo_' + key)]),
                    data.logo,
                    (value) => (data.logo = value)
                )
            ),
            part(text('pictures'), create('p', 'screens-form__hint', text('pictures_text')), pictures),
            part(text('layers'), layers, add),
            kept
        );
        form.append(left, right);

        const send = async () => {
            isSending = true;
            showMessage('');
            update();
            const token = screen?.token ?? (choice === 'replace' ? existing.token : '');
            const next = { ...data, name: choice === 'replace' ? data.name : name.value.trim() };
            if (existing && choice === 'new') {
                // The booth makes a new ID from the name.
                delete next.id;
            }
            if (Object.keys(next.pictures).length === 0) {
                delete next.pictures;
            }
            try {
                state = await request({ action: 'save', data: JSON.stringify(next), token });
                show();
                dialog.close();
                openToast(text('saved_own', next.name), 'isSuccess', 5000);
                showCard(state.saved);
            } catch (error) {
                // The form stays open, so nothing is lost.
                showMessage(getErrorText(error));
            } finally {
                isSending = false;
                update();
            }
        };
        const button = createButton('', '', send);
        const update = () => {
            const warnings = getWarnings(data);
            view.replaceChildren(createView(data, urls, which));
            tabs.querySelectorAll('button').forEach((tab) =>
                tab.setAttribute('aria-pressed', String(tab.dataset.screen === which))
            );
            notes.replaceChildren(
                ...warnings.map(([words, isError]) =>
                    create('p', 'qr-note' + (isError ? ' qr-note--error' : ''), words)
                )
            );
            showFiles();
            nameRow.hidden = choice !== 'new';
            kept.hidden = choice !== 'replace' && !screen;
            button.textContent = text(
                isSending ? 'uploading' : choice === 'replace' ? 'package_replace' : screen ? 'save' : 'package_add'
            );
            button.disabled =
                isSending ||
                choice === '' ||
                (choice === 'new' && name.value.trim() === '') ||
                warnings.some(([, isError]) => isError);
        };
        const title = found ? text('upload_title') : screen ? text('edit_title', screen.name) : text('new');
        openDialog(title, [form, message], [button]);
        dialog.classList.add('screens__dialog--form');
        update();
        (isReplaceable ? choices.querySelector('input') : name).focus({ preventScroll: true });
    };

    // ---------------------------------------------------------------- animation menu

    const motionMenu = createMotionMenu({
        element: byId('motion'),
        dialog,
        settings,
        text,
        create,
        createButton,
        createView,
        openDialog,
        save: (fields) => save(fields, text('saved'))
    });

    // ---------------------------------------------------------------- start page

    const startMenu = createStartMenu({
        element: byId('start'),
        settings,
        text,
        create,
        createIcon,
        createView,
        showSwitch,
        save: (fields) => save(fields, text('saved_start'))
    });

    // ---------------------------------------------------------------- start

    appCards.forEach((item) => {
        item.button.addEventListener('click', () => !isChosen(item) && choose(item));
        const jobs = {
            large: () => showLarge(item),
            download: () => download(item.look, true),
            copy: () => copy(item.look, true, item.name)
        };
        item.card
            .querySelectorAll('[data-tool]')
            .forEach((button) => button.addEventListener('click', () => state && jobs[button.dataset.tool]()));
    });

    root.querySelectorAll('[data-action="upload"]').forEach((button) =>
        button.addEventListener('click', () => chooseFile('.zip,application/zip', uploadPackage))
    );
    root.querySelector('[data-action="new"]').addEventListener('click', () => edit({}));
    // A ZIP can be dropped on the page. Without this, the browser would leave the page and open the file.
    ['dragover', 'drop'].forEach((type) =>
        root.addEventListener(type, (event) => {
            if (!event.dataTransfer?.types.includes('Files')) {
                return;
            }
            event.preventDefault();
            const file = event.dataTransfer.files[0];
            if (type === 'drop' && file && state && !dialog.open) {
                uploadPackage(file);
            }
        })
    );

    byDate.addEventListener('click', () =>
        save({ name: 'season', value: state.season === 'auto' ? NORMAL : 'auto' }, text('saved'))
    );

    random.addEventListener('change', () => {
        const isOn = random.checked;
        save({ name: 'season_random', value: isOn ? 'on' : 'off' }, text(isOn ? 'random_saved_on' : 'saved')).finally(
            // Nothing was saved, so the box goes back.
            () => state && (random.checked = state.random.on && !random.disabled)
        );
    });

    animations.addEventListener('click', () =>
        save({ name: 'animations', value: state.animations ? 'off' : 'on' }, text('saved'))
    );

    load();
});
