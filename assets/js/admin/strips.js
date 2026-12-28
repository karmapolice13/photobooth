/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast stripsMath */
/*
 * The Strip Designs page (admin/strips). api/strips.php checks and saves everything, and draws the finished
 * picture. The view with the boxes is only close to it. stripsMath.js has the positions and photo numbers.
 */
$(function () {
    const root = document.getElementById('strips');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const math = stripsMath;
    const API = environment.publicFolders.api + '/strips.php';
    const DRAFT = 'photobooth-strips-draft';
    const SHEET = 'two-up-sheet';
    const OVERLAY = 'overlay';
    const CANVAS = {
        'single-strip': { width: 600, height: 1800 },
        [SHEET]: { width: 1200, height: 1800 }
    };
    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
    // The same files that the server draws with
    const DATE_FONTS = { dosis: '"Strip Dosis"', script: '"Strip Script"' };
    const DATE_COLORS = {
        brown: '#4c371c',
        orange: '#df7b3a',
        gold: '#d9b36a',
        cream: '#efe8d3',
        white: '#ffffff'
    };
    // Drawing takes longer on a slow computer. Then staff ask for the preview themselves.
    const SLOW_PREVIEW = 4000;
    // Only for the view with the boxes. The preview shows the real filter.
    const FILTERS = {
        antique: 'sepia(0.4) contrast(1.1)',
        aqua: 'hue-rotate(150deg) saturate(0.8)',
        blue: 'sepia(1) hue-rotate(180deg) saturate(2)',
        blur: 'blur(6px)',
        cool: 'saturate(0.9) hue-rotate(10deg)',
        everglow: 'sepia(0.3) brightness(1.05)',
        grayscale: 'grayscale(1)',
        green: 'sepia(1) hue-rotate(70deg) saturate(2)',
        negate: 'invert(1)',
        pink: 'sepia(1) hue-rotate(280deg) saturate(2)',
        red: 'sepia(1) hue-rotate(310deg) saturate(3)',
        retro: 'grayscale(0.6) sepia(0.3)',
        'selective-blur': 'blur(2px)',
        'sepia-dark': 'sepia(1) brightness(0.8)',
        'sepia-light': 'sepia(0.8) contrast(0.75) brightness(1.25)',
        smooth: 'blur(1px)',
        summer: 'saturate(1.4) sepia(0.2)',
        vintage: 'sepia(0.5) contrast(0.9)',
        washed: 'contrast(0.8) brightness(1.15)',
        yellow: 'sepia(1) saturate(2)'
    };

    const nothing = () => undefined;
    const find = (selector) => root.querySelector(selector);
    const all = (selector) => [...root.querySelectorAll(selector)];
    const text = (key, ...values) =>
        values.reduce((result, value) => result.replace('%s', () => value), settings.texts['strips:' + key] ?? key);
    const countText = (count) =>
        count === 1
            ? settings.texts.strip_design_photo
            : settings.texts.strip_design_photos.replace('%s', String(count));
    const create = (tag, className = '', content = null) => {
        const element = document.createElement(tag);
        element.className = className;
        if (content !== null) {
            element.textContent = content;
        }

        return element;
    };
    const createIcon = (name) => create('i', 'fa ' + name);
    const createButton = (label, icon, onClick, className = 'strips-button strips-button--plain') => {
        const button = create('button', className);
        button.type = 'button';
        if (icon) {
            button.append(createIcon(icon), ' ');
        }
        button.append(label);
        button.addEventListener('click', onClick);

        return button;
    };
    const toast = (message, type = 'isSuccess', duration = 3500) => openToast(message, type, duration);

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '', detail = '') {
            super(message);
            this.reason = reason;
            // Name of a file in a design file
            this.detail = detail;
        }
    }

    const readError = (status, body) => {
        try {
            const { reason, error, detail } = JSON.parse(body);

            return new RequestError(reason ?? 'server', error, detail);
        } catch {
            // From version 8.6 on, PHP refuses a request that is too large by itself, with a web page.
            return new RequestError(status === 413 ? 'upload_limit' : 'server', 'HTTP ' + status);
        }
    };

    const createBody = (fields) => {
        const body = new FormData();
        Object.entries(fields).forEach(([key, value]) => {
            if (value !== null) {
                body.append(key, typeof value === 'object' && !(value instanceof Blob) ? JSON.stringify(value) : value);
            }
        });
        body.set(csrf.key, csrf.token);

        return body;
    };

    // The login may have changed the token. Nothing was done yet, so it is safe to send it again.
    const withFreshToken = async (send) => {
        try {
            return await send();
        } catch (error) {
            if (error.reason !== 'csrf' || !(await photoboothTools.refreshCsrfToken())) {
                throw error;
            }

            return send();
        }
    };

    const request = (action, fields = {}, isFile = false) =>
        withFreshToken(async () => {
            const isList = ['list', 'get', 'download'].includes(action);
            let response;
            let body;
            try {
                response = await fetch(isList ? `${API}?${new URLSearchParams({ action, ...fields })}` : API, {
                    method: isList ? 'GET' : 'POST',
                    body: isList ? undefined : createBody({ action, ...fields }),
                    cache: 'no-store',
                    credentials: 'same-origin',
                    signal: AbortSignal.timeout(90000)
                });
                body = response.ok && isFile ? await response.blob() : await response.text();
            } catch (error) {
                throw new RequestError('offline', String(error));
            }
            if (!response.ok) {
                throw readError(response.status, body);
            }
            if (isFile) {
                return body;
            }
            try {
                return JSON.parse(body);
            } catch {
                throw new RequestError('server', 'No JSON');
            }
        });

    // fetch() cannot report the progress of an upload.
    const upload = (action, file, onProgress, onStart) =>
        withFreshToken(
            () =>
                new Promise((resolve, reject) => {
                    const xhr = new XMLHttpRequest();
                    xhr.open('POST', API);
                    xhr.upload.addEventListener('progress', ({ loaded, total }) => onProgress(loaded / total));
                    xhr.addEventListener('load', () => {
                        if (xhr.status !== 200) {
                            reject(readError(xhr.status, xhr.responseText));

                            return;
                        }
                        try {
                            resolve(JSON.parse(xhr.responseText));
                        } catch {
                            reject(new RequestError('server', 'No JSON'));
                        }
                    });
                    xhr.addEventListener('error', () => reject(new RequestError('offline')));
                    xhr.addEventListener('abort', () => reject(new RequestError('canceled')));
                    onStart(() => xhr.abort());
                    xhr.send(createBody({ action, template: file }));
                })
        );

    // ---------------------------------------------------------------- questions and errors

    const dialog = find('#strips-dialog');
    let closeDialog = nothing;

    /**
     * @param {object} content title, text (string, element, or a list of them), and buttons: [value, label, isMain]
     * @returns {Promise<string>} Value of the button, or "" after Escape
     */
    const ask = ({ title, content = [], buttons = [['', text('ok'), true]] }) =>
        new Promise((resolve) => {
            closeDialog('');
            const heading = create('h2', '', title);
            heading.id = 'strips-dialog-title';
            const bar = create('div', 'strips-dialog__buttons');
            closeDialog = (value) => {
                closeDialog = nothing;
                if (dialog.open) {
                    dialog.close();
                }
                resolve(value);
            };
            // The event comes late: by then the next dialog can be open, and it must stay.
            dialog.onclose = () => {
                if (!dialog.open) {
                    closeDialog('');
                }
            };
            const close = closeDialog;
            bar.append(
                ...buttons.map(([value, label, isMain]) => {
                    const button = createButton(
                        label,
                        '',
                        () => close(value),
                        'strips-button' + (isMain ? '' : ' strips-button--plain')
                    );
                    button.dataset.answer = value;

                    return button;
                })
            );
            dialog.replaceChildren(
                heading,
                ...[content].flat().map((item) => (typeof item === 'string' ? create('p', '', item) : item)),
                bar
            );
            dialog.showModal();
            bar.lastElementChild?.focus();
        });

    // Messages of the server are in English and name fields of the file. These are for staff.
    const explain = (message) => {
        const known = [
            [/is not transparent where photo (\d+) shows/, 'error_not_clear'],
            [/^"(.+)" has the same group and shotCount/, 'error_same_group'],
            [/(strip\.json|\S+\.(?:png|jpe?g)) is missing/i, 'error_file_missing'],
            [/^name must have/, 'error_name'],
            [/^season/, 'error_season']
        ].find(([pattern]) => pattern.test(message));
        if (!known) {
            return text('error_invalid', message);
        }
        const value = message.match(known[0])[1] ?? '';

        return text(known[1], known[1] === 'error_same_group' ? getName(value) : value);
    };

    /**
     * @returns {Promise<boolean>} True if staff want to try again
     */
    const showError = async (error, canRetry = false) => {
        const retry = [
            ['', text('close'), false],
            ['retry', text('retry'), true]
        ];
        const buttons = canRetry ? retry : undefined;
        let title = text('error_title');
        let content = text('error_' + error.reason);
        if (error.reason === 'offline') {
            title = text('error_offline_title');
        } else if (error.reason === 'login' || error.reason === 'csrf') {
            title = text('error_login_title');
            const link = create('a', 'strips-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            content = [text('error_login'), link];
        } else if (error.reason === 'invalid') {
            content = explain(error.message);
        } else if (!settings.texts['strips:error_' + error.reason]) {
            content = text('error_server');
        }
        photoboothTools.console.log('ERROR: Strip designs: ' + error.reason, error.message);

        return (await ask({ title, content, buttons })) === 'retry';
    };

    /** Runs a job that waits for the server. Buttons are off until it has ended. */
    let isBusy = false;
    const run = async (job, canRetry = true) => {
        if (isBusy) {
            return undefined;
        }
        for (;;) {
            isBusy = true;
            root.classList.add('is-busy');
            let failure;
            try {
                return await job();
            } catch (error) {
                failure = error instanceof RequestError ? error : new RequestError('server', String(error));
            } finally {
                isBusy = false;
                root.classList.remove('is-busy');
            }
            if (
                !(await showError(failure, canRetry && ['offline', 'login', 'csrf', 'server'].includes(failure.reason)))
            ) {
                return undefined;
            }
        }
    };

    // ---------------------------------------------------------------- picture with sample photos

    const samples = settings.samples.map(({ url, w, h }) => {
        const sample = { url, w, h };
        const image = new Image();
        image.addEventListener('load', () => {
            // The browser has turned photos from a phone upright.
            if (sample.w !== image.naturalWidth || sample.h !== image.naturalHeight) {
                [sample.w, sample.h] = [image.naturalWidth, image.naturalHeight];
                if (editor) {
                    draw();
                }
            }
        });
        image.src = url;

        return sample;
    });
    const isOnItsSide = Math.abs(settings.cameraRotation) === 90;
    const getSample = (index) => samples[(index - 1) % samples.length];
    const getSampleSize = (index) => {
        const { w, h } = getSample(index) ?? { w: 3, h: 2 };

        return isOnItsSide ? { w: h, h: w } : { w, h };
    };

    const dateSizes = new Map();
    const measureDate = ({ font, format }) => {
        const key = font + format;
        if (!dateSizes.has(key)) {
            const context = create('canvas').getContext('2d');
            context.font = '100px ' + DATE_FONTS[font];
            context.fontKerning = 'none';
            const { text: content, letters } = settings.dates[format];
            const { actualBoundingBoxLeft: left, actualBoundingBoxRight: right } = context.measureText(content);
            const { actualBoundingBoxAscent: top, actualBoundingBoxDescent: bottom } = context.measureText(letters);
            dateSizes.set(key, { left: -left, right, top: -top, bottom });
        }

        return dateSizes.get(key);
    };
    const drawDates = (picture, dates) => {
        const createShape = (name) => document.createElementNS('http://www.w3.org/2000/svg', name);
        const shapes = [...picture.querySelectorAll('.strips-picture__date')];
        dates.forEach((date, position) => {
            let shape = shapes[position];
            if (!shape) {
                shape = createShape('svg');
                shape.classList.add('strips-picture__date');
                shape.append(createShape('text'));
                picture.append(shape);
            }
            Object.assign(shape.style, {
                left: date.x + 'px',
                top: date.y + 'px',
                width: date.w + 'px',
                height: date.h + 'px'
            });
            const { size, x, y } = math.placeDate(date, measureDate(date));
            const words = shape.firstChild;
            words.textContent = settings.dates[date.format].text;
            words.setAttribute('x', x);
            words.setAttribute('y', y);
            words.style.font = `${size}px ${DATE_FONTS[date.font]}`;
            words.style.fill = date.color;
        });
        shapes.slice(dates.length).forEach((shape) => shape.remove());
    };

    /** Draws a design in its full size into an element. Elements are kept, so nothing flickers. */
    const drawPicture = (picture, { canvas, slots, dates = [], renderLayer, url }) => {
        picture.classList.add('strips-picture');
        picture.style.width = canvas.width + 'px';
        picture.style.height = canvas.height + 'px';
        let template = picture.querySelector('.strips-picture__template');
        if (!template) {
            template = create('img', 'strips-picture__template');
            template.alt = '';
            template.draggable = false;
            picture.append(template);
        }
        template.hidden = !url;
        if (url && template.getAttribute('src') !== url) {
            template.src = url;
        }
        template.style.zIndex = renderLayer === OVERLAY ? 2 : 0;
        const boxes = [...picture.querySelectorAll('.strips-picture__photo')];
        slots.forEach((slot, position) => {
            let box = boxes[position];
            if (!box) {
                box = create('div', 'strips-picture__photo');
                const image = create('img');
                image.alt = '';
                image.draggable = false;
                box.append(image);
                picture.append(box);
            }
            const image = box.firstChild;
            const sample = getSample(slot.index);
            Object.assign(box.style, {
                left: slot.x + 'px',
                top: slot.y + 'px',
                width: slot.w + 'px',
                height: slot.h + 'px'
            });
            image.hidden = !sample;
            if (!sample) {
                return;
            }
            if (image.getAttribute('src') !== sample.url) {
                image.src = sample.url;
            }
            const size = getSampleSize(slot.index);
            const place = math.placePhoto(size, slot);
            const scale = place.w / size.w;
            const mirror = (flip) =>
                `scale(${/horizontal|both/.test(flip) ? -1 : 1}, ${/vertical|both/.test(flip) ? -1 : 1})`;
            Object.assign(image.style, {
                width: sample.w * scale + 'px',
                height: sample.h * scale + 'px',
                left: slot.w / 2 + 'px',
                top: slot.h / 2 + 'px',
                filter: FILTERS[slot.filter] ?? '',
                transform:
                    `translate(-50%, -50%) rotate(${slot.rotation}deg) translate(${place.x}px, ${place.y}px) ` +
                    `${mirror(slot.flip)} rotate(${-settings.cameraRotation}deg) ${mirror(settings.cameraFlip)}`
            });
        });
        boxes.slice(slots.length).forEach((box) => box.remove());
        drawDates(picture, dates);
    };

    // ---------------------------------------------------------------- all designs

    let designs = [];
    let editor = null;

    const getName = (id) => designs.find((design) => design.id === id)?.name ?? id;
    const showPage = (name) =>
        all('[data-page]').forEach((page) => {
            page.hidden = page.dataset.page !== name;
        });

    const readDraft = () => {
        try {
            const draft = JSON.parse(localStorage.getItem(DRAFT));

            return draft?.version === 1 && Array.isArray(draft.state?.slots) ? draft : null;
        } catch {
            return null;
        }
    };
    const writeDraft = (draft) => {
        try {
            if (draft) {
                localStorage.setItem(DRAFT, JSON.stringify(draft));
            } else {
                localStorage.removeItem(DRAFT);
            }
        } catch {
            photoboothTools.console.log('ERROR: The unsaved design could not be kept in the browser.');
        }
    };

    // ---------------------------------------------------------------- dates

    // The order on the page. An ID like "christmas-a-3" begins with the season.
    const SEASONS = ['christmas', 'halloween', 'summer'];
    const getLocale = () => {
        // The day before the month, as in the other texts
        const language = settings.language === 'en' ? 'en-GB' : settings.language;
        try {
            return Intl.DateTimeFormat.supportedLocalesOf([language])[0] ?? 'en-GB';
        } catch {
            return 'en-GB';
        }
    };
    const createDateFormat = (options) => new Intl.DateTimeFormat(getLocale(), { timeZone: 'UTC', ...options });
    const dayFormat = createDateFormat({ day: 'numeric', month: 'long' });
    const monthFormat = createDateFormat({ month: 'long' });
    // 2000 has a February 29.
    const toDate = (month, day) => new Date(Date.UTC(2000, month - 1, day));
    const getDayText = (value) => dayFormat.format(toDate(...value.split('-').map(Number))).replaceAll(' ', '\u00a0');
    const getSeasonText = (season) =>
        season ? text('dates_range', getDayText(season.from), getDayText(season.to)) : text('dates_all_year');

    /** Asks for the days. Resolves with undefined after Cancel, and null for all year. */
    const askSeason = async (name, season) => {
        const createSelect = (label, options, value) => {
            const select = create('select');
            select.setAttribute('aria-label', label);
            select.append(...options.map(([option, content]) => new Option(content, option)));
            select.value = value;

            return select;
        };
        const months = [...Array(12).keys()].map((index) => [index + 1, monthFormat.format(toDate(index + 1, 1))]);
        const createDay = (key, value) => {
            const [month, day] = value.split('-').map(Number);
            const monthSelect = createSelect(text(key) + ': ' + text('dates_month'), months, month);
            const daySelect = createSelect(text(key) + ': ' + text('dates_day'), [], '');
            const fillDays = (wanted) => {
                const count = new Date(Date.UTC(2000, Number(monthSelect.value), 0)).getUTCDate();
                daySelect.replaceChildren(...[...Array(count).keys()].map((index) => new Option(index + 1, index + 1)));
                daySelect.value = Math.min(count, wanted);
            };
            fillDays(day);
            monthSelect.addEventListener('change', () => fillDays(Number(daySelect.value)));
            const row = create('div', 'strips-dates__day');
            row.append(create('span', '', text(key)), daySelect, monthSelect);

            return {
                row,
                read: () => [monthSelect, daySelect].map((select) => select.value.padStart(2, '0')).join('-')
            };
        };
        const createChoice = (value, label, isChosen) => {
            const choice = create('label', 'strips-dates__choice');
            const input = create('input');
            Object.assign(input, { type: 'radio', name: 'strips-dates', value, checked: isChosen });
            choice.append(input, create('span', '', label));

            return { choice, input };
        };
        const allYear = createChoice('year', text('dates_all_year'), !season);
        const someDays = createChoice('days', text('dates_some'), Boolean(season));
        const from = createDay('dates_from', season?.from ?? '12-01');
        const to = createDay('dates_to', season?.to ?? '12-31');
        const days = create('div', 'strips-dates__days');
        const summary = create('p', 'strips-dates__summary');
        summary.setAttribute('role', 'status');
        days.append(from.row, to.row);
        const read = () => (someDays.input.checked ? { from: from.read(), to: to.read() } : null);
        const update = () => {
            const value = read();
            days.hidden = !value;
            summary.textContent =
                getSeasonText(value) + (value && value.from > value.to ? ' ' + text('dates_new_year') : '');
        };
        const content = create('div', 'strips-dates');
        content.append(allYear.choice, someDays.choice, days, summary);
        content.addEventListener('change', update);
        update();
        const answer = await ask({
            title: text('dates_title', name),
            content,
            buttons: [
                ['', text('cancel'), false],
                ['save', text('save'), true]
            ]
        });

        return answer === 'save' ? read() : undefined;
    };

    const createSwitch = (label, isOn, onChange) => {
        const element = create('label', 'strips-switch');
        const input = create('input');
        input.type = 'checkbox';
        input.setAttribute('role', 'switch');
        input.checked = isOn;
        input.addEventListener('change', () => onChange(input.checked));
        element.append(input, create('span', '', label));

        return { element, input };
    };

    /** One line about what guests see today, for one design or the versions of a seasonal one */
    const createState = (entries) => {
        const wrong = entries.find(({ data, enabled, used, isToday }) => !data || (enabled && isToday && !used));
        let [icon, state, message] = ['fa-circle-minus', 'is-off', text('state_off')];
        if (wrong) {
            [icon, state, message] = [
                'fa-triangle-exclamation',
                'is-wrong',
                text('state_wrong', explain(wrong.reason ?? ''))
            ];
        } else if (entries.some(({ used }) => used)) {
            [icon, state, message] = ['fa-circle-check', 'is-used', text('state_used')];
        } else if (entries.some(({ enabled }) => enabled)) {
            const waiting = entries.find(({ enabled }) => enabled);
            [icon, state, message] = ['fa-clock', 'is-waiting', text('state_waiting', getDayText(waiting.season.from))];
        }
        const status = create('p', 'strips-card__state ' + state);
        status.append(createIcon(icon), create('span', '', message));

        return status;
    };
    const createDates = (season) => {
        const line = create('p', 'strips-card__dates');
        line.append(createIcon('fa-calendar-days'), create('span', '', getSeasonText(season)));

        return line;
    };

    const createPreview = ({ data, templateUrl }, height = 220) => {
        const scale = height / 1800;
        const frame = create('span', 'strips-card__frame' + (data.sheetMode === SHEET ? ' is-sheet' : ''));
        const picture = create('span');
        drawPicture(picture, { ...data, url: templateUrl });
        picture.style.transform = `scale(${scale})`;
        frame.style.width = data.canvas.width * scale + 'px';
        frame.style.height = data.canvas.height * scale + 'px';
        frame.append(picture);

        return frame;
    };

    // ---------------------------------------------------------------- download

    const download = (id, only) =>
        run(async () => {
            const blob = await request('download', { id, only }, true);
            const link = create('a');
            link.href = URL.createObjectURL(blob);
            const extension = blob.type === 'image/jpeg' ? '.jpg' : '.png';
            link.download = `strip-${id}${only ? extension : '.zip'}`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);

            return link.download;
        });

    /** One design, or the versions of a seasonal one */
    const askDownload = (name, entries) => {
        const status = create('p', 'strips-download__status');
        status.setAttribute('role', 'status');
        const rows = entries.map((entry) => {
            const { id, data } = entry;
            const row = create('div', 'strips-download');
            const createLink = (label, icon, only) => {
                const button = createButton(label, icon, async () => {
                    const file = await download(id, only);
                    if (file) {
                        status.replaceChildren(createIcon('fa-circle-check'), ' ' + text('downloaded', file));
                    }
                });
                button.setAttribute('aria-label', `${name}, ${countText(data.shotCount)}: ${label}`);

                return button;
            };
            const words = create('div', 'strips-download__words');
            const buttons = create('div', 'strips-download__buttons');
            buttons.append(
                createLink(text('download_file'), 'fa-file-zipper', ''),
                ...(data.templateImage ? [createLink(text('download_picture'), 'fa-image', 'picture')] : [])
            );
            words.append(create('h3', '', countText(data.shotCount)), buttons);
            row.append(createPreview(entry, 110), words);

            return row;
        });
        const help = create('dl', 'strips-download__help');
        ['file', 'picture'].forEach((kind) =>
            help.append(
                create('dt', '', text('download_' + kind)),
                create('dd', '', text('download_' + kind + '_text'))
            )
        );

        return ask({
            title: text('download_title', name),
            content: [help, ...rows, status],
            buttons: [['', text('close'), false]]
        });
    };

    // ---------------------------------------------------------------- seasonal designs

    const changeSeasonal = (entries, changes, message) =>
        change(() => request('seasonal', { ids: entries.map(({ id }) => id), ...changes }), message);
    const changeSeasonalDates = async (name, entries) => {
        const season = await askSeason(name, entries[0].season);
        if (season !== undefined) {
            changeSeasonal(entries, { season: season ?? '' }, 'dates_saved');
        }
    };
    const switchSeasonal = (entries, isOn) =>
        changeSeasonal(entries, { enabled: isOn ? '1' : '0' }, isOn ? 'turned_on' : 'turned_off');

    /** The versions of one design with 3 and 4 photos */
    const createSeasonalCard = (entries) => {
        const { name } = entries[0];
        const card = create('article', 'strips-card strips-card--seasonal');
        card.dataset.id = entries[0].id;
        const preview = create('div', 'strips-card__preview');
        preview.append(...entries.filter(({ data }) => data).map((entry) => createPreview(entry)));
        const body = create('div', 'strips-card__body');
        body.append(create('h4', '', name), createDates(entries[0].season), createState(entries));
        const switches = create('div', 'strips-card__switches');
        entries.forEach((entry) => {
            const { element, input } = createSwitch(
                entry.data ? countText(entry.data.shotCount) : entry.id,
                entry.enabled,
                (isOn) => switchSeasonal([entry], isOn)
            );
            input.dataset.id = entry.id;
            input.disabled = !entry.data && !entry.enabled;
            switches.append(element);
        });
        const actions = create('div', 'strips-card__actions');
        actions.append(
            createButton(text('dates'), 'fa-calendar-days', () => changeSeasonalDates(name, entries)),
            createButton(text('copy'), 'fa-clone', () =>
                change(async () => {
                    // The same name puts both copies on one card for guests.
                    let copyName = '';
                    for (const { id } of entries.filter(({ data }) => data)) {
                        const { design } = await request('duplicate', { id, name: copyName });
                        copyName = design.name;
                    }
                }, 'copied_seasonal')
            ),
            createButton(text('download'), 'fa-download', () =>
                askDownload(
                    name,
                    entries.filter(({ data }) => data)
                )
            )
        );
        actions.lastChild.disabled = entries.every(({ data }) => !data);
        body.append(switches, actions);
        card.append(preview, body);

        return card;
    };

    const createSeason = (season, entries) => {
        const name = text('season_' + season);
        const looks = new Map();
        entries.forEach((entry) => {
            const look = entry.data?.group ?? entry.id;
            looks.set(look, [...(looks.get(look) ?? []), entry]);
        });
        const count = entries.filter(({ enabled }) => enabled).length;
        const section = create('section', 'strips-season');
        section.dataset.season = season;
        const words = create('div', 'strips-season__words');
        const hasOneSeason = entries.every((entry) => getSeasonText(entry.season) === getSeasonText(entries[0].season));
        const today = text(entries.some(({ isToday }) => isToday) ? 'season_today' : 'season_not_today');
        words.append(
            create('h3', '', name),
            create('p', '', `${hasOneSeason ? getSeasonText(entries[0].season) : text('dates_different')} · ${today}`)
        );
        const { element, input } = createSwitch(
            text(count === entries.length ? 'season_on' : 'season_off', name),
            count === entries.length,
            (isOn) => switchSeasonal(entries, isOn)
        );
        if (count > 0 && count < entries.length) {
            element.lastChild.textContent = text('season_some', String(count), String(entries.length));
            input.indeterminate = true;
        }
        const header = create('header', 'strips-season__header');
        header.append(
            words,
            createButton(text('dates_season'), 'fa-calendar-days', () => changeSeasonalDates(name, entries)),
            element
        );
        const cards = create('div', 'strips-cards');
        cards.append(
            ...[...looks.values()].map((look) =>
                createSeasonalCard(look.sort((a, b) => (a.data?.shotCount ?? 0) - (b.data?.shotCount ?? 0)))
            )
        );
        section.append(header, cards);

        return section;
    };

    const drawSeasonal = () => {
        const seasonal = designs.filter(({ isSeasonal }) => isSeasonal);
        const getSeason = ({ id }) => id.split('-')[0];
        find('#strips-seasonal').hidden = seasonal.length === 0;
        find('#strips-seasons').replaceChildren(
            ...SEASONS.map((season) => [season, seasonal.filter((entry) => getSeason(entry) === season)])
                .filter(([, entries]) => entries.length)
                .map(([season, entries]) => createSeason(season, entries))
        );
    };

    // ---------------------------------------------------------------- own designs

    const createCard = (design) => {
        const { id, name, enabled, token, data, season } = design;
        const card = create('article', 'strips-card');
        card.dataset.id = id;
        const preview = create('button', 'strips-card__preview');
        preview.type = 'button';
        preview.setAttribute('aria-label', text('edit') + ': ' + name);
        const edit = () => openDesign(design);
        if (data) {
            preview.append(createPreview(design));
            preview.addEventListener('click', edit);
        } else {
            preview.append(createIcon('fa-file-circle-exclamation'));
            preview.disabled = true;
        }
        const body = create('div', 'strips-card__body');
        body.append(create('h2', '', name));
        if (data) {
            const kind = text(data.sheetMode === SHEET ? 'kind_sheet' : 'kind_strip');
            body.append(create('p', '', `${countText(data.shotCount)}, ${kind}`));
            if (data.group) {
                body.append(create('p', 'strips-hint', text('in_group', data.group)));
            }
        }
        if (data) {
            body.append(createDates(season));
        }
        body.append(createState([design]));

        const { element: toggle, input } = createSwitch(text(enabled ? 'on' : 'off'), enabled, (isOn) =>
            change(() => request('enable', { id, token, enabled: isOn ? '1' : '0' }), isOn ? 'turned_on' : 'turned_off')
        );
        // A broken design can only be turned off.
        input.disabled = !data && !enabled;
        const actions = create('div', 'strips-card__actions');
        actions.append(toggle);
        actions.append(
            createButton(text('delete'), 'fa-trash', async () => {
                const answer = await ask({
                    title: text('delete_title', name),
                    content: text('delete_text'),
                    buttons: [
                        ['', text('cancel'), false],
                        ['delete', text('delete'), true]
                    ]
                });
                if (answer === 'delete') {
                    change(() => request('delete', { id, token }), 'deleted');
                }
            })
        );
        if (data) {
            actions.append(createButton(text('edit'), 'fa-pen', edit, 'strips-button'));
            actions.append(
                createButton(text('copy'), 'fa-clone', () => change(() => request('duplicate', { id }), 'copied'))
            );
            actions.append(
                createButton(text('dates'), 'fa-calendar-days', async () => {
                    const next = await askSeason(name, season);
                    if (next !== undefined) {
                        change(() => request('season', { id, token, season: next ?? '' }), 'dates_saved');
                    }
                })
            );
        }
        if (data) {
            actions.append(createButton(text('download'), 'fa-download', () => askDownload(name, [design])));
            if (data.templateImage) {
                actions.append(
                    createButton(text('replace_picture'), 'fa-image', () =>
                        chooseFile((file) => replaceTemplate(design, file))
                    )
                );
            }
        }
        body.append(actions);
        card.append(preview, body);

        return card;
    };

    const drawList = () => {
        const used = designs.filter((design) => design.used);
        let state = text('booth_menu', String(used.length));
        if (used.length === 0) {
            state = text('booth_none');
        } else if (used.length === 1) {
            state = text('booth_one', used[0].name);
        }
        const own = designs.filter(({ isSeasonal }) => !isSeasonal);
        find('#strips-state').textContent = state;
        find('#strips-cards').replaceChildren(...own.map(createCard));
        root.classList.toggle('is-empty', own.length === 0);
        drawSeasonal();
        const draft = readDraft();
        find('#strips-draft').hidden = !draft;
        if (draft) {
            find('#strips-draft p').textContent = text('draft', draft.name || text('new_design'));
        }
    };

    const loadList = async () => {
        ({ designs } = await request('list'));
    };

    const showList = async () => {
        editor = null;
        history.replaceState(null, '', location.pathname);
        await run(loadList);
        showPage('list');
        drawList();
    };

    /** Something on the list. It is loaded again in any case, because it may have been changed elsewhere. */
    const change = async (job, message) => {
        const isDone = await run(async () => {
            await job();

            return true;
        });
        await run(loadList);
        drawList();
        if (isDone) {
            toast(text(message));
        }
    };

    // ---------------------------------------------------------------- import

    const isPackage = ({ name }) => /\.zip$/i.test(name);
    const getLimit = (file) => (isPackage(file) ? settings.maxPackageBytes : settings.maxBytes);
    const getSizeText = (limit = settings.maxBytes) => text('upload_limit', String(Math.floor(limit / 1048576)));

    const readSize = async (file) => {
        try {
            const picture = await createImageBitmap(file);
            const { width, height } = picture;
            picture.close();

            return { width, height };
        } catch {
            return null;
        }
    };

    const showRefusal = async (file, { reason, detail = '' }) => {
        const size = await readSize(file);
        const content = create('div', 'strips-refusal');
        const words = create('div');
        const key = reason === 'picture_shape' && size && size.width > size.height ? 'picture_lying' : reason;
        words.append(
            create('p', '', detail === 'screen.json' ? text('refused_screen') : text('refused_' + key, detail))
        );
        if (size) {
            const picture = create('img');
            picture.alt = '';
            picture.src = URL.createObjectURL(file);
            picture.addEventListener('load', () => URL.revokeObjectURL(picture.src));
            const figure = create('figure');
            figure.append(picture, create('figcaption', '', `${size.width} × ${size.height} px`));
            content.append(figure);
        }
        if (['picture_shape', 'picture_too_small'].includes(reason)) {
            const sizes = create('ul');
            sizes.append(
                create('li', '', text('size_strip') + ': 600 × 1800 px'),
                create('li', '', text('size_sheet') + ': 1200 × 1800 px')
            );
            words.append(create('p', '', text('refused_needed')), sizes, create('p', '', text('refused_canva')));
        }
        content.append(words);
        await ask({ title: text(isPackage(file) ? 'refused_file_title' : 'refused_title'), content });
    };

    /**
     * Sends a file. The question stays open until the next job is done, so staff see that something happens.
     * @param {string} action import for a picture, or package for a design file
     * @param {function(object): Promise<object>} next Gets the answer of the server
     * @returns {Promise<object|undefined>} What the next job returns, or undefined after an error or Cancel
     */
    const sendFile = async (file, action, next) => {
        if (!file || isBusy) {
            return undefined;
        }
        const isPicture = /\.(png|jpe?g)$/i.test(file.name) || ['image/png', 'image/jpeg'].includes(file.type);
        if (action === 'import' && !isPicture) {
            await showRefusal(file, { reason: isPackage(file) ? 'package_here' : 'picture_type' });

            return undefined;
        }
        if (file.size > getLimit(file)) {
            await showTooLarge(file);

            return undefined;
        }
        let refused = null;
        const result = await run(async () => {
            const bar = create('progress');
            bar.max = 1;
            const state = create('p', '', text('uploading'));
            state.setAttribute('role', 'status');
            let cancel = nothing;
            const waiting = ask({
                title: file.name,
                content: [state, bar],
                buttons: [['cancel', text('cancel'), false]]
            });
            let isDone = false;
            let isCanceled = false;
            waiting.then(() => {
                if (!isDone) {
                    isCanceled = true;
                    cancel();
                }
            });
            try {
                const answer = await upload(
                    action,
                    file,
                    (share) => {
                        bar.value = share;
                        if (share >= 1) {
                            bar.removeAttribute('value');
                            state.textContent = text('checking');
                        }
                    },
                    (abort) => {
                        cancel = abort;
                    }
                );
                const value = await next(answer);

                return isCanceled ? undefined : value;
            } catch (error) {
                if (isCanceled || error.reason === 'canceled') {
                    return undefined;
                }
                if (settings.texts['strips:refused_' + error.reason]) {
                    refused = error;

                    return undefined;
                }
                throw error;
            } finally {
                isDone = true;
                if (!isCanceled) {
                    closeDialog('');
                }
                await waiting;
            }
        });
        if (refused?.reason === 'upload_limit') {
            await showTooLarge(file);
        } else if (refused) {
            await showRefusal(file, refused);
        }

        return result;
    };
    const showTooLarge = (file) =>
        ask({
            title: text(isPackage(file) ? 'refused_file_title' : 'refused_title'),
            content: [text('refused_upload_limit'), getSizeText(getLimit(file))]
        });
    const importFile = (file) => sendFile(file, 'import', async (answer) => answer.picture);

    // What happens with the next chosen file
    let onFile = nothing;
    const chooseFile = (job, isPackageAllowed = false) => {
        const input = find('#strips-file');
        input.accept = 'image/png,image/jpeg,.png,.jpg,.jpeg' + (isPackageAllowed ? ',.zip' : '');
        onFile = job;
        input.value = '';
        input.click();
    };

    /** A file for the open design, or a new design or a design file on the list */
    const useFile = (file) => (file && !editor && isPackage(file) ? addPackage(file) : usePicture(file));

    // ---------------------------------------------------------------- design file and another picture

    const loadPreview = async (data) => {
        const blob = await request('preview', { data }, true);
        const picture = create('img');
        picture.alt = '';
        picture.src = URL.createObjectURL(blob);
        await picture.decode().catch(nothing);
        URL.revokeObjectURL(picture.src);

        return picture;
    };
    const createFigure = (picture, label) => {
        const figure = create('figure');
        picture.alt = label;
        figure.append(picture, create('figcaption', '', label));

        return figure;
    };
    const createCoveredNote = () => {
        const note = create('div', 'strips-note strips-note--warning');
        note.append(createIcon('fa-triangle-exclamation'), create('p', '', text('covered')));

        return note;
    };

    /** Shows what is in a design file, and asks what to do with it. */
    const askPackage = async (found) => {
        const { data, existing, newName, isCovered, picture } = found;
        const isOwn = existing !== null && !existing.isSeasonal;
        let choice = isOwn ? '' : 'new';
        const words = create('div');
        const facts = create('p');
        const kind = text(data.sheetMode === SHEET ? 'kind_sheet' : 'kind_strip');
        facts.append(create('strong', '', data.name), create('br'), `${countText(data.shotCount)}, ${kind}`);
        const dates = createDates(data.season ?? null);
        words.append(facts, dates);
        if (data.dates) {
            words.append(create('p', '', text('package_date')));
        }
        if (isCovered) {
            words.append(createCoveredNote());
        }

        const name = create('input');
        Object.assign(name, { type: 'text', maxLength: 40, value: newName, id: 'strips-package-name' });
        name.autocomplete = 'off';
        const nameRow = create('div', 'strips-row');
        const nameLabel = create('label', '', text(existing ? 'package_new_name' : 'name'));
        nameLabel.htmlFor = name.id;
        nameRow.append(nameLabel, name);
        const update = () => {
            const button = dialog.querySelector('[data-answer="save"]');
            nameRow.hidden = choice !== 'new';
            kept.hidden = choice !== 'replace';
            button.disabled = choice === '' || (choice === 'new' && name.value.trim() === '');
            button.textContent = text(choice === 'replace' ? 'package_replace' : 'package_add');
        };
        name.addEventListener('input', update);
        if (existing?.isSeasonal) {
            words.append(create('p', '', text('package_seasonal', existing.name)));
        } else if (isOwn) {
            const choices = create('fieldset', 'strips-dates');
            choices.append(create('legend', '', text('package_exists')));
            [
                ['replace', text('package_choice_replace', existing.name)],
                ['new', text('package_choice_new')]
            ].forEach(([value, label]) => {
                const element = create('label', 'strips-dates__choice');
                const input = create('input');
                Object.assign(input, { type: 'radio', name: 'strips-package', value });
                input.addEventListener('change', () => {
                    choice = value;
                    update();
                });
                element.append(input, create('span', '', label));
                choices.append(element);
            });
            words.append(choices);
        }
        const kept = create('p', '', text('old_kept'));
        words.append(kept, nameRow, create('p', 'strips-hint', text('package_off')));
        const content = create('div', 'strips-refusal strips-refusal--large');
        content.append(createFigure(picture, text('preview_title')), words);
        const answer = ask({
            title: text('package_title'),
            content,
            buttons: [
                ['', text('cancel'), false],
                ['save', text('package_add'), true]
            ]
        });
        update();
        if (isOwn) {
            dialog.querySelector('[name="strips-package"]').focus();
        }
        if ((await answer) !== 'save') {
            return null;
        }
        if (choice === 'replace') {
            return { data, token: existing.token, keep: '1' };
        }
        const next = { ...data, name: name.value.trim() };
        if (existing) {
            // The booth makes a new ID from the name. Versions with the same name belong together.
            delete next.id;
            if (data.group) {
                next.group = next.name;
            }
        }

        return { data: next, token: null };
    };

    const showCard = (id) =>
        find(`#strips-cards [data-id="${CSS.escape(id)}"]`)?.scrollIntoView({ block: 'center', behavior: 'smooth' });

    const addPackage = async (file) => {
        const found = await sendFile(file, 'package', async (answer) => ({
            ...answer.package,
            picture: await loadPreview(answer.package.data)
        }));
        const fields = found && (await askPackage(found));
        if (!fields) {
            return;
        }
        const answer = await run(() => request('save', fields));
        await run(loadList);
        drawList();
        if (!answer) {
            return;
        }
        const { id, name, token } = answer.design;
        showCard(id);
        const next = await ask({
            title: text(fields.token ? 'package_replaced' : 'package_added', name),
            content: text('package_added_text'),
            buttons: [
                ['', text('package_later'), false],
                ['on', text('package_turn_on'), true]
            ]
        });
        if (next === 'on') {
            await change(() => request('enable', { id, token, enabled: '1' }), 'turned_on');
            showCard(id);
        }
    };

    /** Another picture for a saved design. Until staff agree, only a copy of the new picture waits on the booth. */
    const replaceTemplate = async (design, file) => {
        const { id, name, token, data } = design;
        const found = await sendFile(file, 'import', async ({ picture }) => {
            const proposal = await request('propose', { id, picture: picture.name });

            return {
                ...proposal,
                before: await loadPreview(data).catch(() => null),
                after: await loadPreview(proposal.data)
            };
        });
        if (!found) {
            return;
        }
        const pictures = create('div', 'strips-compare');
        if (found.before) {
            pictures.append(createFigure(found.before, text('picture_before')), createIcon('fa-arrow-right'));
        }
        pictures.append(createFigure(found.after, text('picture_after')));
        const answer = await ask({
            title: text('replace_title', name),
            content: [
                pictures,
                ...(found.isCovered ? [createCoveredNote()] : []),
                text('replace_text'),
                text('old_kept')
            ],
            buttons: [
                ['', text('cancel'), false],
                ['save', text('replace_picture'), true]
            ]
        });
        if (answer === 'save') {
            await change(() => request('save', { data: found.data, token, keep: '1' }), 'picture_replaced');
            showCard(id);
        }
    };

    // ---------------------------------------------------------------- a picture for the editor

    /** A new design on the list, or another picture for the open one */
    const usePicture = async (file) => {
        const picture = await importFile(file);
        if (!picture) {
            return;
        }
        if (editor) {
            replacePicture(picture);

            return;
        }
        if (!(await canDropDraft())) {
            return;
        }
        const twin = math.findTwin(picture.slots.map(math.createSlot), 4);
        openEditor({
            id: null,
            token: null,
            name: file.name
                .replace(/\.[^.]*$/, '')
                .replace(/[_\s]+/g, ' ')
                .trim()
                .slice(0, 40),
            enabled: true,
            group: '',
            state: {
                picture,
                sheetMode: picture.sheetMode,
                renderLayer: picture.renderLayer,
                isTwin: picture.sheetMode === SHEET && (twin !== null || picture.slots.length === 0),
                slots: twin ?? picture.slots.map(math.createSlot),
                dates: []
            },
            saved: null,
            suggested: picture.renderLayer
        });
        if (picture.slots.length) {
            toast(text('suggested_boxes', String(picture.slots.length)));
        }
    };

    // There is one draft. A new design would replace it.
    const canDropDraft = async () => {
        const draft = readDraft();
        if (!draft) {
            return true;
        }
        const answer = await ask({
            title: text('draft_replace_title'),
            content: text('draft_replace_text', draft.name || text('new_design')),
            buttons: [
                ['', text('cancel'), false],
                ['drop', text('draft_discard'), true]
            ]
        });
        if (answer === 'drop') {
            writeDraft(null);
        }

        return answer === 'drop';
    };

    // ---------------------------------------------------------------- editor

    const stage = find('#strips-stage');
    const sheet = find('#strips-sheet');
    const picture = create('div');
    const cutLine = create('div', 'strips-cutline');
    const boxLayer = create('div', 'strips-boxes');
    const lineLayer = create('div', 'strips-lines');
    sheet.append(picture, cutLine, boxLayer, lineLayer);

    const isSheet = () => editor.state.sheetMode === SHEET;
    const getSlots = () => math.expand(editor.state.slots, editor.state.isTwin);
    const getSlot = () => editor.state.slots[editor.selected] ?? null;
    const getDates = () => math.expand(editor.state.dates, editor.state.isTwin);
    // Each strip of a sheet can have its own date.
    const getDateHalf = () => (isSheet() && !editor.state.isTwin ? editor.dateHalf : 0);
    const getDatePosition = () => {
        const isHere = (date) => date !== undefined && math.getHalf(date) === getDateHalf();
        const { dates } = editor.state;

        return isHere(dates[editor.date]) ? editor.date : dates.findIndex(isHere);
    };
    const getDate = () => editor.state.dates[getDatePosition()] ?? null;
    const getContent = () => JSON.stringify([editor.name.trim(), editor.enabled, editor.group.trim(), editor.state]);
    const isDirty = () => editor !== null && editor.saved !== getContent();

    const getData = () => {
        const { state, id, name, enabled, group, season } = editor;

        return {
            schemaVersion: 2,
            ...(id === null ? {} : { id }),
            name: name.trim(),
            enabled,
            ...(group.trim() === '' ? {} : { group: group.trim() }),
            // Changed on the page with all designs, not here
            ...(season ? { season } : {}),
            shotCount: math.countPhotos(state.slots),
            sheetMode: state.sheetMode,
            renderLayer: state.renderLayer,
            canvas: CANVAS[state.sheetMode],
            ...(state.picture ? { templateImage: state.picture.name } : {}),
            slots: getSlots(),
            ...(state.dates.length ? { dates: getDates() } : {})
        };
    };

    // Name and group may be unfinished, and they do not change the picture.
    const getPreviewData = () => {
        const data = getData();
        delete data.name;
        delete data.group;

        return data;
    };

    const openEditor = ({
        id,
        token,
        name,
        enabled,
        group,
        season = null,
        state,
        saved,
        suggested = null,
        reset = null,
        version: draft = null
    }) => {
        // Drafts from before version 1.3.0 have no dates.
        [state, reset].filter(Boolean).forEach((part) => {
            part.dates ??= [];
        });
        editor = {
            id,
            token,
            name,
            enabled,
            group,
            season,
            state,
            saved: null,
            // For "Start again"
            first: JSON.parse(JSON.stringify(reset ?? state)),
            history: math.createHistory(state),
            selected: state.slots.length ? 0 : -1,
            tab: 'photos',
            date: 0,
            dateHalf: 0,
            mode: 'box',
            zoom: 1,
            suggested,
            cut: null,
            hasDraft: draft !== null
        };
        if (saved === true) {
            editor.saved = getContent();
        } else if (saved) {
            editor.saved = saved;
        }
        preview.reset();
        find('#strips-name').value = name;
        find('#strips-enabled').checked = enabled;
        closeDialog('');
        showPage('editor');
        showTab(state.picture && state.slots.length === 0 && state.renderLayer === OVERLAY ? 'template' : 'photos');
        fillGroups();
        history.replaceState(null, '', id === null ? location.pathname : '#' + id);
        find('.strips-panel').scrollTop = 0;
        stage.scrollTo(0, 0);
        setMode('box');
        refresh();
        if (id !== null && state.picture && !suggested) {
            // Only a hint, so it may fail without a message.
            const opened = editor;
            request('suggest', { picture: state.picture.name, id })
                .then(({ shotCount }) => {
                    opened.suggested = shotCount ? OVERLAY : 'underlay';
                    if (editor === opened) {
                        refresh();
                    }
                })
                .catch(nothing);
        }
    };

    const describeDesign = ({ id, token, name, enabled, data, templateUrl, original, originalUrl }) => {
        const slots = data.slots.map(math.createSlot);
        const dates = data.dates ?? [];
        const twinDates = math.findTwinDates(dates);
        const twin = data.sheetMode === SHEET && twinDates ? math.findTwin(slots) : null;

        return {
            id,
            token,
            name,
            enabled,
            group: data.group ?? '',
            season: data.season ?? null,
            state: {
                picture: data.templateImage
                    ? { name: data.templateImage, url: templateUrl, original, originalUrl }
                    : null,
                sheetMode: data.sheetMode,
                renderLayer: data.renderLayer,
                isTwin: twin !== null,
                slots: twin ?? slots,
                dates: twin ? twinDates : dates
            },
            saved: true
        };
    };

    const openDesign = async ({ id }) => {
        if (!(await canDropDraft())) {
            return;
        }
        const answer = await run(() => request('get', { id }));
        if (!answer) {
            await run(loadList);
            drawList();
        } else if (answer.design.data) {
            openEditor(describeDesign(answer.design));
        } else {
            showError(new RequestError('invalid', answer.design.reason ?? ''));
        }
    };

    /** Changes the state in one step that can be undone. Equal keys right after each other are one step. */
    const commit = (changes, key = null) => {
        Object.assign(editor.state, changes);
        editor.cut = null;
        editor.history.push(editor.state, key);
        refresh();
    };
    const setSlots = (slots, key = null) => commit({ slots }, key);
    const changeSlot = (changes, key = null) =>
        setSlots(
            editor.state.slots.map((slot, position) => (position === editor.selected ? { ...slot, ...changes } : slot)),
            key
        );
    const setDates = (dates, key = null) => commit({ dates }, key);
    const changeDate = (changes, key = null) => {
        const selected = getDatePosition();
        setDates(
            editor.state.dates.map((date, position) => (position === selected ? { ...date, ...changes } : date)),
            key
        );
    };
    const travel = (direction) => {
        editor.state = editor.history[direction]();
        editor.cut = null;
        editor.selected = Math.min(editor.selected, editor.state.slots.length - 1);
        refresh();
    };

    /** Everything after a change: view, panel, unsaved work, and preview */
    const refresh = () => {
        draw();
        drawPanel();
        const dirty = isDirty();
        const saved = find('#strips-saved');
        saved.textContent = text(dirty ? 'unsaved' : 'saved');
        saved.classList.toggle('is-dirty', dirty);
        if (dirty) {
            const { id, token, name, enabled, group, season, state, saved: before, first } = editor;
            writeDraft({ version: 1, id, token, name, enabled, group, season, state, saved: before, reset: first });
            editor.hasDraft = true;
        } else if (editor.hasDraft) {
            // Another window may have its own draft, so only the own one is removed.
            editor.hasDraft = false;
            writeDraft(null);
        }
        preview.update();
    };

    // ---------------------------------------------------------------- view with the boxes

    let scale = 0.3;

    const draw = () => {
        const { state, selected, zoom, mode, cut } = editor;
        const canvas = CANVAS[state.sheetMode];
        const slots = getSlots();
        scale = math.getScale(stage.clientWidth - 32, stage.clientHeight - 32, canvas, zoom);
        sheet.style.width = canvas.width * scale + 'px';
        sheet.style.height = canvas.height * scale + 'px';
        drawPicture(picture, {
            canvas,
            slots,
            dates: getDates(),
            renderLayer: cut ? OVERLAY : state.renderLayer,
            url: (cut ?? state.picture)?.url
        });
        picture.style.transform = `scale(${scale})`;
        cutLine.hidden = !isSheet();
        // The edges of the holes would be hidden under the boxes.
        boxLayer.hidden = cut !== null;
        stage.dataset.mode = mode;

        const isDate = editor.tab === 'date';
        const drawBoxes = (key, places, count, isSelected, describe) => {
            const boxes = [...boxLayer.querySelectorAll(`[data-${key}]`)];
            places.forEach((place, position) => {
                const own = position % count;
                let box = boxes[position];
                if (!box) {
                    box = create('div', 'strips-box' + (key === 'date' ? ' strips-box--date' : ''));
                    box.tabIndex = 0;
                    box.setAttribute('role', 'button');
                    box.append(
                        ...(key === 'date' ? [] : [create('span', 'strips-box__number')]),
                        ...HANDLES.map((name) => {
                            const handle = create('span', 'strips-handle strips-handle--' + name);
                            handle.dataset.handle = name;

                            return handle;
                        })
                    );
                    boxLayer.append(box);
                }
                box.dataset[key] = position;
                box.setAttribute('aria-pressed', String(isSelected(own)));
                box.classList.toggle('is-selected', isSelected(own));
                box.classList.toggle('is-small', Math.min(place.w, place.h) * scale < 80);
                Object.assign(box.style, {
                    left: place.x * scale + 'px',
                    top: place.y * scale + 'px',
                    width: place.w * scale + 'px',
                    height: place.h * scale + 'px'
                });
                describe(box, place);
            });
            boxes.slice(places.length).forEach((box) => box.remove());
        };
        drawBoxes(
            'position',
            slots,
            state.slots.length,
            (own) => !isDate && own === selected,
            (box, { index }) => {
                box.setAttribute('aria-label', text('box_label', String(index)));
                box.firstChild.textContent = index;
            }
        );
        const selectedDate = getDatePosition();
        drawBoxes(
            'date',
            getDates(),
            state.dates.length,
            (own) => isDate && own === selectedDate,
            (box, { format }) => box.setAttribute('aria-label', text('date_label', settings.dates[format].text))
        );
        find('#strips-stage-hint').textContent = text(state.slots.length === 0 ? 'hint_empty' : 'hint_' + mode);
    };

    const drawLines = ({ x, y } = { x: [], y: [] }) => {
        const doubled = editor?.state.isTwin ? x.flatMap((line) => [line, line + math.HALF]) : x;
        lineLayer.replaceChildren(
            ...doubled.map((line) => {
                const element = create('span', 'strips-line strips-line--x');
                element.style.left = line * scale + 'px';

                return element;
            }),
            ...y.map((line) => {
                const element = create('span', 'strips-line strips-line--y');
                element.style.top = line * scale + 'px';

                return element;
            })
        );
    };

    // The panel always shows the settings of the selected box.
    const select = (position) => {
        if (editor.selected !== position || editor.tab === 'date') {
            editor.selected = position;
            if (editor.tab === 'date') {
                showTab('photos');
            }
            draw();
            drawPanel();
        }
    };
    const selectDate = (position) => {
        if (editor.tab !== 'date' || getDatePosition() !== position) {
            editor.date = position;
            editor.dateHalf = math.getHalf(editor.state.dates[position]);
            showTab('date');
            draw();
            drawPanel();
        }
    };
    /** "slots" or "dates", and the place in that list */
    const readBox = ({ dataset }) => {
        const kind = 'date' in dataset ? 'dates' : 'slots';

        return { kind, position: Number(dataset.date ?? dataset.position) % editor.state[kind].length };
    };
    const selectBox = ({ kind, position }) => (kind === 'dates' ? selectDate : select)(position);

    const setMode = (mode) => {
        editor.mode = mode;
        all('[data-mode]').forEach((button) => {
            if (button.tagName === 'BUTTON') {
                button.setAttribute('aria-pressed', String(button.dataset.mode === mode));
            }
        });
        draw();
    };

    const isSnapOn = () => find('[data-action="snap"]').getAttribute('aria-pressed') === 'true';
    // Always the same distance for the finger, however large the picture is shown
    const getMoveOptions = (selected, kind = 'slots') => ({
        others: [
            ...(kind === 'dates' ? editor.state.slots : []),
            ...editor.state[kind].filter((box, position) => position !== selected)
        ],
        threshold: isSnapOn() ? 7 / scale : 0,
        ...(kind === 'dates' ? { limits: math.DATE_LIMITS } : { canChangeHalf: isSheet() && !editor.state.isTwin })
    });
    const replaceBox = (kind, position, box) => {
        editor.state[kind] = editor.state[kind].map((other, place) => (place === position ? box : other));
    };

    let drag = null;

    boxLayer.addEventListener('pointerdown', (event) => {
        const box = event.target.closest('.strips-box');
        if (!box || !event.isPrimary || event.button !== 0 || drag || isBusy) {
            return;
        }
        const { kind, position } = readBox(box);
        selectBox({ kind, position });
        box.focus({ preventScroll: true });
        drag = {
            box,
            kind,
            position,
            id: event.pointerId,
            handle: editor.mode === 'box' || kind === 'dates' ? (event.target.dataset.handle ?? '') : '',
            start: editor.state[kind][position],
            x: event.clientX,
            y: event.clientY,
            // A tap only selects the box.
            isMoving: false,
            tolerance: event.pointerType === 'mouse' ? 2 : 6
        };
        box.setPointerCapture(event.pointerId);
        event.preventDefault();
    });
    boxLayer.addEventListener('pointermove', (event) => {
        if (!drag || event.pointerId !== drag.id) {
            return;
        }
        const [wayX, wayY] = [event.clientX - drag.x, event.clientY - drag.y];
        if (!drag.isMoving && Math.hypot(wayX, wayY) < drag.tolerance) {
            return;
        }
        drag.isMoving = true;
        const [dx, dy] = [wayX / scale, wayY / scale];
        const { kind, position, handle, start } = drag;
        let box;
        let lines;
        if (editor.mode === 'photo' && kind === 'slots') {
            box = math.panPhoto(getSampleSize(start.index), start, dx, dy);
        } else {
            const options = getMoveOptions(position, kind);
            ({ box, lines } = handle
                ? math.resizeBox(start, handle, dx, dy, options)
                : math.moveBox(start, dx, dy, options));
        }
        replaceBox(kind, position, box);
        editor.cut = null;
        draw();
        drawLines(lines);
        drawBoxFields();
        drawDateFields();
    });
    const endDrag = (event) => {
        if (!drag || event.pointerId !== drag.id) {
            return;
        }
        const { isMoving, kind, position, start } = drag;
        drag = null;
        drawLines();
        if (!isMoving) {
            return;
        }
        if (event.type === 'pointercancel') {
            replaceBox(kind, position, start);
        }
        commit({});
    };
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((name) => boxLayer.addEventListener(name, endDrag));
    const isDateBox = ({ target }) => target.closest('[data-date]') !== null;
    boxLayer.addEventListener('dblclick', (event) => {
        if (!isDateBox(event)) {
            setMode(editor.mode === 'box' ? 'photo' : 'box');
        }
    });
    boxLayer.addEventListener('focusin', ({ target }) => {
        if (!drag && target.matches('.strips-box')) {
            selectBox(readBox(target));
        }
    });
    boxLayer.addEventListener(
        'wheel',
        (event) => {
            if (editor.mode !== 'photo' || !getSlot() || isDateBox(event)) {
                return;
            }
            event.preventDefault();
            const zoom = Math.min(4, Math.max(1, getSlot().zoom * (event.deltaY < 0 ? 1.05 : 1 / 1.05)));
            changeSlot({ zoom: Math.round(zoom * 100) / 100 }, 'zoom');
        },
        { passive: false }
    );
    boxLayer.addEventListener('keydown', (event) => {
        const ways = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
        const isDate = isDateBox(event);
        const slot = isDate ? getDate() : getSlot();
        if (!slot || event.ctrlKey || event.metaKey || event.altKey || drag) {
            return;
        }
        if (ways[event.key]) {
            event.preventDefault();
            const [dx, dy] = ways[event.key].map((way) => way * (event.shiftKey ? 10 : 1));
            if (isDate) {
                changeDate(math.moveBox(slot, dx, dy, { limits: math.DATE_LIMITS }).box, 'keys');
            } else if (editor.mode === 'photo') {
                const limit = (value) => Math.min(100, Math.max(-100, value));
                changeSlot({ panX: limit(slot.panX - dx), panY: limit(slot.panY - dy) }, 'keys');
            } else {
                const { others, canChangeHalf } = getMoveOptions(editor.selected);
                changeSlot(math.moveBox(slot, dx, dy, { others, canChangeHalf }).box, 'keys');
            }
        } else if (event.key === 'Delete') {
            event.preventDefault();
            if (isDate) {
                switchDate(false);
            } else {
                actions.remove();
            }
        }
    });
    document.addEventListener('keydown', (event) => {
        if (!editor || dialog.open || !(event.ctrlKey || event.metaKey)) {
            return;
        }
        const key = event.key.toLowerCase();
        // Text fields have their own undo.
        if (key === 's') {
            event.preventDefault();
            actions.save();
        } else if (['z', 'y'].includes(key) && !event.target.matches('input[type="text"], input[type="number"]')) {
            event.preventDefault();
            const direction = key === 'y' || event.shiftKey ? 'redo' : 'undo';
            travel(direction);
        }
    });
    new ResizeObserver(() => {
        if (editor) {
            draw();
        }
    }).observe(stage);

    // ---------------------------------------------------------------- panel

    const showTab = (name) => {
        editor.tab = name;
        all('[data-tab]').forEach((tab) => {
            const isActive = tab.dataset.tab === name;
            tab.setAttribute('aria-selected', String(isActive));
            tab.tabIndex = isActive ? 0 : -1;
            find('#strips-' + tab.dataset.tab).hidden = !isActive;
        });
    };
    const press = (button, isPressed) => button.setAttribute('aria-pressed', String(isPressed));
    const writeOutput = (input) => {
        const output = input.parentElement.querySelector('output');
        const value = input.dataset.photo === 'zoom' ? Math.round(input.value * 100) : input.value;
        output.textContent = value + output.dataset.unit;
    };

    const drawBoxFields = () => {
        const slot = getSlot();
        if (!slot) {
            return;
        }
        all('[data-box]').forEach((input) => {
            input.value = slot[input.dataset.box];
        });
        const place = math.placePhoto(getSampleSize(slot.index), slot);
        all('[data-photo]').forEach((input) => {
            input.value = slot[input.dataset.photo];
            // Nothing is cut off in this direction, so there is nothing to move.
            input.disabled =
                (input.dataset.photo === 'panX' && !place.freeX) || (input.dataset.photo === 'panY' && !place.freeY);
            writeOutput(input);
        });
    };

    const drawDateFields = () => {
        const date = getDate();
        if (date) {
            all('[data-date-box]').forEach((input) => {
                input.value = date[input.dataset.dateBox];
            });
        }
    };
    const drawDatePanel = () => {
        const date = getDate();
        const half = getDateHalf();
        find('#strips-date-sides').hidden = !isSheet() || editor.state.isTwin;
        all('[data-date-half]').forEach((button) => press(button, Number(button.dataset.dateHalf) === half));
        find('#strips-date-on').checked = date !== null;
        find('#strips-date-box').hidden = !date;
        if (date) {
            drawDateFields();
            all('[data-date-value]').forEach((button) => {
                const [field, value] = button.dataset.dateValue.split(':');
                press(button, date[field].toLowerCase() === value);
            });
            find('#strips-date-color').value = date.color.toLowerCase();
        }
    };

    const drawPanel = () => {
        const { state, selected, cut, suggested } = editor;
        const { slots, isTwin, renderLayer } = state;
        const slot = getSlot();
        const count = math.countPhotos(slots);
        find('#strips-start').hidden = slots.length > 0;
        find('#strips-count').hidden = slots.length === 0;
        find('#strips-count').textContent = text('guests_take', countText(count));
        find('#strips-twin-row').hidden = !isSheet();
        find('#strips-twin').checked = isTwin;
        find('#strips-twin-text').textContent = text(isTwin ? 'twin_on' : 'twin_off');
        find('#strips-box').hidden = !slot;
        find('#strips-no-box').hidden = slot !== null || slots.length === 0;
        if (slot) {
            const side = isSheet() && !isTwin ? text(math.getHalf(slot) ? 'side_right' : 'side_left') : '';
            find('#strips-box-title').textContent = text('box_title', String(slot.index)) + (side ? ' – ' + side : '');
            find('#strips-numbers').replaceChildren(
                ...math.getChoices(slots, selected).map((number) => {
                    const button = createButton(
                        String(number),
                        '',
                        () => setSlots(math.setNumber(editor.state.slots, editor.selected, number)),
                        ''
                    );
                    button.dataset.number = number;
                    press(button, number === slot.index);

                    return button;
                })
            );
            drawBoxFields();
            all('[data-photo-value]').forEach((button) => {
                const [field, value] = button.dataset.photoValue.split(':');
                press(button, slot[field] === value);
            });
            all('[data-flip]').forEach((button) => press(button, [button.dataset.flip, 'both'].includes(slot.flip)));
            find('#strips-filter').value = slot.filter ?? '';
        }

        const isJpg = /\.jpe?g$/i.test(state.picture?.name ?? '');
        all('[name="strips-layer"]').forEach((input) => {
            input.checked = input.value === renderLayer;
            input.disabled = input.value === OVERLAY ? isJpg : !state.picture;
            input.closest('label').querySelector('em').hidden = input.value !== suggested;
        });
        find('#strips-layer-hint').hidden = !isJpg;
        find('#strips-cut').hidden = !state.picture;
        find('#strips-cut-result').hidden = !cut;
        find('[data-action="cut"]').disabled = slots.length === 0;
        find('[data-action="cut-undo"]').disabled = !state.picture || state.picture.name === state.picture.original;

        find('[data-action="undo"]').disabled = !editor.history.canUndo();
        find('[data-action="redo"]').disabled = !editor.history.canRedo();
        find('[data-action="add"]').disabled = !math.canAdd(slots, isTwin);
        find('[data-action="duplicate"]').disabled = !math.canAdd(slots, isTwin);
        find('[data-action="suggest"]').disabled = !state.picture;
        find('[data-action="smaller"]').disabled = editor.zoom <= 1;
        find('[data-action="larger"]').disabled = editor.zoom >= 4;
        drawGroup();
        drawDatePanel();
    };

    const drawCut = (kind) => {
        all('[data-cut]').forEach((button) => press(button, button.dataset.cut === kind));
        all('[data-cut-for]').forEach((row) => {
            row.hidden = row.dataset.cutFor !== kind;
        });
        find('#strips-cut-help').textContent = text('cut_help_' + kind);
    };
    const getCutKind = () => find('[data-cut][aria-pressed="true"]').dataset.cut;

    const fillGroups = () => {
        const select = find('#strips-group');
        const own = designs.filter(({ isSeasonal }) => !isSeasonal);
        const groups = [...new Set([...own.map(({ data }) => data?.group), editor.group])].filter(Boolean).sort();
        select.replaceChildren(
            new Option(text('group_none'), ''),
            ...groups.map((group) => new Option(group, 'group:' + group)),
            new Option(text('group_new'), 'new')
        );
        select.value = editor.group ? 'group:' + editor.group : '';
        find('#strips-group-new-row').hidden = true;
    };
    const drawGroup = () => {
        const group = editor.group.trim();
        const count = math.countPhotos(editor.state.slots);
        const members = designs.filter(({ id, data }) => group && id !== editor.id && data?.group === group);
        find('#strips-group-members').textContent = members.length
            ? text(
                  'group_members',
                  members.map(({ name, data }) => `${name} (${countText(data.shotCount)})`).join(', ')
              )
            : '';
        const conflict = members.find(({ enabled, data }) => enabled && data.shotCount === count);
        find('#strips-group-conflict').hidden = !conflict;
        if (conflict) {
            find('#strips-group-conflict p').textContent = text('error_same_group', conflict.name);
        }
    };

    // ---------------------------------------------------------------- preview of the real renderer

    const preview = (function () {
        const box = find('#strips-preview');
        const image = box.querySelector('img');
        const message = box.querySelector('.strips-preview__picture p');
        const state = find('#strips-preview-state');
        const button = find('[data-action="toggle-preview"]');
        let shown = null;
        let timer;
        let isDrawing = false;
        let duration = 0;

        const isOpen = () => root.classList.contains('has-preview');
        // The name and the group do not change the picture.
        const getKey = () => JSON.stringify(editor.state);

        const load = async () => {
            clearTimeout(timer);
            if (!editor || isDrawing || !isOpen()) {
                return;
            }
            const key = getKey();
            const opened = editor;
            if (editor.state.slots.length === 0) {
                shown = key;
                image.hidden = true;
                message.textContent = text('hint_empty');
                state.textContent = '';

                return;
            }
            isDrawing = true;
            state.textContent = text('preview_drawing');
            const start = performance.now();
            let result = '';
            try {
                const blob = await request('preview', { data: getPreviewData() }, true);
                URL.revokeObjectURL(image.src);
                image.src = URL.createObjectURL(blob);
                image.hidden = false;
                duration = performance.now() - start;
            } catch (error) {
                image.hidden = true;
                result =
                    error.reason === 'invalid'
                        ? explain(error.message)
                        : (settings.texts['strips:error_' + error.reason] ?? text('error_server'));
            }
            isDrawing = false;
            if (editor !== opened) {
                update();

                return;
            }
            shown = key;
            message.textContent = result;
            state.textContent = text('preview_current');
            update();
        };
        const update = () => {
            clearTimeout(timer);
            if (!editor || !isOpen() || shown === getKey()) {
                return;
            }
            if (duration > SLOW_PREVIEW) {
                state.textContent = text('preview_old');
            } else {
                state.textContent = text('preview_drawing');
                timer = setTimeout(load, 500);
            }
        };
        const toggle = (value) => {
            root.classList.toggle('has-preview', value);
            press(button, value);
            if (value) {
                load();
            }
            draw();
        };

        return {
            load,
            update,
            toggle: () => toggle(!isOpen()),
            reset: () => {
                shown = null;
                image.hidden = true;
                message.textContent = '';
                // Beside the boxes if there is space for both
                const hasSpace = window.innerWidth >= 1180;
                root.classList.toggle('has-preview', hasSpace);
                press(button, hasSpace);
            }
        };
    })();

    // ---------------------------------------------------------------- actions

    const setTwin = async (isOn) => {
        if (!isOn) {
            commit({ isTwin: false, slots: getSlots(), dates: getDates() });

            return;
        }
        const { slots, isLossy } = math.makeTwin(editor.state.slots);
        const { dates, isLossy: isDateLossy } = math.makeTwinDates(editor.state.dates);
        if (isLossy || isDateLossy) {
            const answer = await ask({
                title: text('twin_title'),
                content: text('twin_text'),
                buttons: [
                    ['', text('cancel'), false],
                    ['twin', text('twin_yes'), true]
                ]
            });
            if (answer !== 'twin') {
                find('#strips-twin').checked = false;

                return;
            }
        }
        editor.selected = Math.min(editor.selected, slots.length - 1);
        commit({ isTwin: true, slots, dates });
    };

    const replacePicture = (next) => {
        const { state } = editor;
        const changes = { picture: next, renderLayer: next.renderLayer, sheetMode: next.sheetMode };
        const twin = math.findTwin(next.slots.map(math.createSlot), 4);
        if (state.slots.length === 0) {
            changes.slots = twin ?? next.slots.map(math.createSlot);
            changes.isTwin = next.sheetMode === SHEET && (twin !== null || next.slots.length === 0);
        } else if (next.sheetMode !== state.sheetMode) {
            // From a strip to a sheet with two of them, or only the left half of a sheet
            const isWider = next.sheetMode === SHEET;
            changes.slots = isWider || state.isTwin ? state.slots : math.makeTwin(state.slots).slots;
            changes.isTwin = isWider;
        }
        if ('isTwin' in changes) {
            changes.dates = math.convertDates(state.dates, state, {
                isTwin: changes.isTwin,
                isSheet: next.sheetMode === SHEET
            });
        }
        editor.suggested = next.renderLayer;
        if (changes.slots) {
            editor.selected = changes.slots.length ? 0 : -1;
        }
        const isCovered = state.slots.length > 0 && state.renderLayer === OVERLAY && next.renderLayer !== OVERLAY;
        commit(changes);
        if (isCovered) {
            ask({ title: text('replaced'), content: text('covered') });
        } else {
            toast(text('replaced'));
        }
    };

    const save = async () => {
        if (editor.name.trim() === '') {
            await ask({ title: text('not_saved'), content: text('error_name') });
            find('#strips-name').focus();

            return false;
        }
        if (editor.state.slots.length === 0) {
            await ask({ title: text('not_saved'), content: text('no_boxes') });

            return false;
        }
        const opened = editor;
        const content = getContent();
        let conflict = null;
        const answer = await run(async () => {
            try {
                return await request('save', { data: getData(), token: editor.token });
            } catch (error) {
                if (!['stale', 'not_found', 'exists'].includes(error.reason)) {
                    throw error;
                }
                conflict = error.reason;

                return undefined;
            }
        });
        if (conflict) {
            return solveConflict(conflict);
        }
        if (!answer || editor !== opened) {
            return false;
        }
        const { design } = answer;
        const isNew = editor.id === null;
        Object.assign(editor, { id: design.id, token: design.token, saved: content });
        // Its pictures have moved to the folder of the design. The old addresses end after some days.
        await run(loadList);
        history.replaceState(null, '', '#' + design.id);
        refresh();
        const used = designs.filter((entry) => entry.used).length;
        if (design.enabled && !design.isToday) {
            toast(text('saved_waiting', getDayText(design.season.from)), 'isSuccess', 5000);
        } else if (design.enabled && !design.used) {
            await ask({ title: text('saved_unused_title'), content: explain(design.reason ?? '') });
        } else if (isNew) {
            await ask({
                title: text('saved_title'),
                content: [
                    text(design.enabled ? 'saved_text' : 'saved_off'),
                    text(used > 1 ? 'booth_menu' : 'saved_menu', String(used))
                ]
            });
        } else {
            toast(text('saved_reload'), 'isSuccess', 5000);
        }

        return true;
    };

    const solveConflict = async (reason) => {
        const isGone = reason !== 'stale';
        const answer = await ask({
            title: text(isGone ? 'gone_title' : 'stale_title'),
            content: text(isGone ? 'gone_text' : 'stale_text'),
            buttons: [
                ['', text('cancel'), false],
                ...(isGone
                    ? []
                    : [
                          ['other', text('stale_other'), false],
                          ['mine', text('stale_mine'), false]
                      ]),
                ['new', text('stale_new'), true]
            ]
        });
        if (answer === '') {
            return false;
        }
        if (answer === 'new') {
            // The picture is only in the folder of the old design if it was not imported lately.
            if (!isGone && editor.id !== null) {
                const copy = await run(() => request('duplicate', { id: editor.id, name: editor.name.trim() }));
                if (!copy) {
                    return false;
                }
                Object.assign(editor, { id: copy.design.id, token: copy.design.token });
            } else {
                Object.assign(editor, { id: null, token: null });
            }

            return save();
        }
        const latest = await run(() => request('get', { id: editor.id }));
        if (!latest) {
            return false;
        }
        if (answer === 'mine') {
            editor.token = latest.design.token;
            editor.season = latest.design.season;

            return save();
        }
        writeDraft(null);
        await run(loadList);
        if (latest.design.data) {
            openEditor(describeDesign(latest.design));
        } else {
            showList();
        }

        return false;
    };

    const close = async () => {
        if (isDirty()) {
            const answer = await ask({
                title: text('leave_title'),
                content: text('leave_text'),
                buttons: [
                    ['', text('stay'), false],
                    ['leave', text('leave'), false],
                    ['save', text('save'), true]
                ]
            });
            if (answer === '' || (answer === 'save' && !(await save()))) {
                return;
            }
        }
        writeDraft(null);
        showList();
    };

    const print = async () => {
        if (editor.state.slots.length === 0) {
            await ask({ title: text('test_print'), content: text('no_boxes') });

            return;
        }
        const answer = await ask({
            title: text('test_print'),
            content: text('test_print_text'),
            buttons: [
                ['', text('cancel'), false],
                ['print', text('test_print'), true]
            ]
        });
        if (answer !== 'print') {
            return;
        }
        await run(async () => {
            const blob = await request('preview', { data: getPreviewData(), sheet: '1' }, true);
            const url = URL.createObjectURL(blob);
            await photoboothTools.printSheet({ url, copies: 1 });
            setTimeout(() => URL.revokeObjectURL(url), 60000);
            // Only once, because a second try could count the sheet twice or even print again.
            const { counted } = await request('printed').catch(() => ({ counted: false }));
            if (!counted) {
                toast(text('test_print_lost'), 'isError', 8000);
            }
        });
    };

    const cut = async () => {
        const slots = getSlots();
        const kind = getCutKind();
        const { state } = editor;
        let place = null;
        const answer = await run(async () => {
            try {
                return await request('cut', {
                    picture: state.picture.original ?? state.picture.name,
                    id: editor.id ?? '',
                    boxes: slots.map(({ x, y, w, h }) => ({ x, y, w, h })),
                    mode: kind,
                    radius: find('#strips-radius').value,
                    tolerance: find('#strips-tolerance').value
                });
            } catch (error) {
                if (error.reason !== 'no_area') {
                    throw error;
                }
                place = slots[Number(error.message.match(/Box (\d+)/)?.[1] ?? 1) - 1];

                return undefined;
            }
        });
        if (place) {
            await ask({ title: text('cut'), content: text('error_no_area', String(place.index)) });
        } else if (answer) {
            editor.cut = answer.picture;
            refresh();
            find('#strips-cut-result').scrollIntoView({ block: 'nearest' });
        }
    };

    const suggest = async () => {
        const answer = await run(() => request('suggest', { picture: editor.state.picture.name, id: editor.id ?? '' }));
        if (!answer) {
            return;
        }
        if (answer.shotCount === 0) {
            await ask({ title: text('suggest'), content: text('suggest_none') });

            return;
        }
        const slots = answer.slots.map(math.createSlot);
        const { state } = editor;
        // Different dates stay as they are.
        const hasTwinDates = state.isTwin || math.findTwinDates(state.dates) !== null;
        const twin = isSheet() && hasTwinDates ? math.findTwin(slots, 4) : null;
        const isTwin = twin !== null;
        editor.selected = 0;
        editor.suggested = OVERLAY;
        commit({
            slots: twin ?? slots,
            isTwin,
            dates: math.convertDates(state.dates, state, { isTwin, isSheet: isSheet() }),
            renderLayer: OVERLAY
        });
        toast(text('suggested_boxes', String(answer.slots.length)));
    };

    /** Looks at the template, so a new date can be read and does not cover the artwork */
    const createLook = () => {
        const template = picture.querySelector('.strips-picture__template');
        if (!editor.state.picture || !template.naturalWidth) {
            return undefined;
        }
        const { width, height } = CANVAS[editor.state.sheetMode];
        const canvas = create('canvas');
        [canvas.width, canvas.height] = [width / 4, height / 4];
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(template, 0, 0, canvas.width, canvas.height);

        return ({ x, y, w, h }) => {
            const { data } = context.getImageData(x / 4, y / 4, w / 4, h / 4);
            const values = Array.from(
                { length: data.length / 4 },
                (item, pixel) =>
                    (0.299 * data[pixel * 4] + 0.587 * data[pixel * 4 + 1] + 0.114 * data[pixel * 4 + 2]) / 255
            );
            const light = values.reduce((sum, value) => sum + value, 0) / values.length;

            return { light, detail: values.reduce((sum, value) => sum + (value - light) ** 2, 0) / values.length };
        };
    };

    const switchDate = (isOn) => {
        const { dates, slots } = editor.state;
        const half = getDateHalf();
        if (!isOn) {
            setDates(dates.filter((date) => math.getHalf(date) !== half));

            return;
        }
        // The second strip begins with the date of the first one.
        const [other] = dates;
        editor.date = dates.length;
        setDates([
            ...dates,
            other
                ? { ...other, x: (other.x % math.HALF) + half * math.HALF }
                : math.createDate(half, slots, createLook())
        ]);
    };

    const actions = {
        'pick-color': async () => {
            try {
                const { sRGBHex } = await new window.EyeDropper().open();
                changeDate({ color: sRGBHex.toLowerCase() });
            } catch {
                // Canceled with Escape
            }
        },
        import: () => chooseFile(useFile, true),
        replace: () => chooseFile(usePicture),
        close,
        save,
        print,
        cut,
        suggest,
        'continue-draft': async () => {
            const draft = readDraft();
            if (draft) {
                await run(loadList);
                // The imported picture is removed after some days, but the saved design has its own copy.
                const design = designs.find(({ id, data }) => id === draft.id && data);
                if (draft.state.picture && design?.data.templateImage === draft.state.picture.name) {
                    draft.state.picture.url = design.templateUrl;
                }
                openEditor(draft);
            }
        },
        'discard-draft': () => {
            writeDraft(null);
            drawList();
        },
        'toggle-preview': () => preview.toggle(),
        'refresh-preview': () => preview.load(),
        add: () => {
            const slots = math.addSlot(editor.state.slots, editor.selected < 0 ? undefined : editor.selected);
            editor.selected = slots.length - 1;
            setSlots(slots);
        },
        duplicate: () => {
            const slots = math.duplicateSlot(editor.state.slots, editor.selected);
            editor.selected = slots.length - 1;
            setSlots(slots);
            toast(text('duplicated', String(slots[editor.selected].index)));
        },
        remove: () => {
            const slots = math.removeSlot(editor.state.slots, editor.selected);
            editor.selected = Math.min(editor.selected, slots.length - 1);
            setSlots(slots);
        },
        snap: () => press(find('[data-action="snap"]'), !isSnapOn()),
        undo: () => travel('undo'),
        redo: () => travel('redo'),
        reset: () => {
            editor.selected = editor.first.slots.length ? 0 : -1;
            commit(JSON.parse(JSON.stringify(editor.first)));
            toast(text('reset_done'));
        },
        smaller: () => {
            editor.zoom = Math.max(1, editor.zoom / 1.4);
            editor.zoom = editor.zoom < 1.05 ? 1 : editor.zoom;
            drawPanel();
            draw();
        },
        larger: () => {
            editor.zoom = Math.min(4, editor.zoom * 1.4);
            drawPanel();
            draw();
            boxLayer.querySelector('.is-selected')?.scrollIntoView({ block: 'center', inline: 'center' });
        },
        'reset-photo': () => changeSlot(math.PHOTO_DEFAULTS),
        'use-for-all': () => {
            const { fit, zoom, panX, panY, rotation, flip, filter } = getSlot();
            const photo = { fit, zoom, panX, panY, rotation, flip, filter };
            setSlots(editor.state.slots.map((slot) => ({ ...slot, ...photo })));
            toast(text('used_for_all'));
        },
        'cut-use': () => {
            commit({ picture: editor.cut, renderLayer: OVERLAY });
            toast(text('cut_done'));
        },
        'cut-cancel': () => {
            editor.cut = null;
            refresh();
        },
        'cut-undo': () => {
            const { original, originalUrl } = editor.state.picture;
            commit({
                picture: { name: original, url: originalUrl, original, originalUrl },
                renderLayer: 'underlay'
            });
        }
    };

    const openTab = (name) => {
        showTab(name);
        // The selected box changes with the tab.
        draw();
    };
    root.addEventListener('click', ({ target }) => {
        const button = target.closest('button');
        if (!button || isBusy) {
            return;
        }
        const { action, mode, tab, even, photoValue, flip, cut: kind, dateValue, dateHalf } = button.dataset;
        if (action) {
            actions[action]();
        } else if (mode) {
            setMode(mode);
        } else if (tab) {
            openTab(tab);
        } else if (dateValue) {
            const [field, value] = dateValue.split(':');
            changeDate({ [field]: value });
        } else if (dateHalf) {
            editor.dateHalf = Number(dateHalf);
            draw();
            drawPanel();
        } else if (even) {
            editor.selected = 0;
            setSlots(math.createEvenSlots(Number(even)));
        } else if (photoValue) {
            const [field, value] = photoValue.split(':');
            changeSlot({ [field]: value });
        } else if (flip) {
            const flips = new Set({ both: ['horizontal', 'vertical'], none: [] }[getSlot().flip] ?? [getSlot().flip]);
            if (!flips.delete(flip)) {
                flips.add(flip);
            }
            changeSlot({ flip: flips.size === 2 ? 'both' : ([...flips][0] ?? 'none') });
        } else if (kind) {
            editor.cut = null;
            drawCut(kind);
            refresh();
        }
    });
    find('.strips-tabs').addEventListener('keydown', ({ key }) => {
        const tabs = all('[data-tab]');
        const step = { ArrowRight: 1, ArrowLeft: -1 }[key];
        if (step) {
            const next = tabs[(tabs.indexOf(document.activeElement) + step + tabs.length) % tabs.length];
            openTab(next.dataset.tab);
            next.focus();
        }
    });
    all('[data-photo]').forEach((input) =>
        input.addEventListener('input', () => {
            changeSlot({ [input.dataset.photo]: Number(input.value) }, input.dataset.photo);
        })
    );
    all('[data-box]').forEach((input) =>
        input.addEventListener('change', () => {
            const value = Number.parseInt(input.value, 10);
            if (!getSlot() || Number.isNaN(value)) {
                drawBoxFields();

                return;
            }
            const box = { ...getSlot(), [input.dataset.box]: value };
            const half =
                isSheet() && !editor.state.isTwin && input.dataset.box === 'x'
                    ? math.getHalf(box)
                    : math.getHalf(getSlot());
            changeSlot(math.clampBox(box, half), 'field-' + input.dataset.box);
            drawBoxFields();
        })
    );
    find('#strips-date-on').addEventListener('change', ({ target }) => switchDate(target.checked));
    find('#strips-date-color').addEventListener('input', ({ target }) => changeDate({ color: target.value }, 'color'));
    all('[data-date-box]').forEach((input) =>
        input.addEventListener('change', () => {
            const value = Number.parseInt(input.value, 10);
            const date = getDate();
            if (date && !Number.isNaN(value)) {
                const box = { ...date, [input.dataset.dateBox]: value };
                changeDate(math.clampBox(box, math.getHalf(date), math.DATE_LIMITS), 'date-' + input.dataset.dateBox);
            }
            drawDateFields();
        })
    );
    all('#strips-radius, #strips-tolerance').forEach((input) =>
        input.addEventListener('input', () => {
            writeOutput(input);
            if (editor.cut) {
                editor.cut = null;
                refresh();
            }
        })
    );
    find('#strips-filter').addEventListener('change', ({ target }) => changeSlot({ filter: target.value || null }));
    find('#strips-twin').addEventListener('change', ({ target }) => setTwin(target.checked));
    all('[name="strips-layer"]').forEach((input) =>
        input.addEventListener('change', () => commit({ renderLayer: input.value }))
    );
    find('#strips-name').addEventListener('input', ({ target }) => {
        editor.name = target.value;
        refresh();
    });
    find('#strips-enabled').addEventListener('change', ({ target }) => {
        editor.enabled = target.checked;
        refresh();
    });
    find('#strips-group').addEventListener('change', ({ target }) => {
        const isNew = target.value === 'new';
        find('#strips-group-new-row').hidden = !isNew;
        find('#strips-group-new').value = '';
        editor.group = isNew ? '' : target.value.replace(/^group:/, '');
        if (isNew) {
            find('#strips-group-new').focus();
        }
        refresh();
    });
    find('#strips-group-new').addEventListener('input', ({ target }) => {
        editor.group = target.value;
        refresh();
    });
    find('#strips-file').addEventListener('change', ({ target }) => onFile(target.files[0]));

    // Files can be dropped anywhere. Without this, the browser would open them and leave the page.
    let dragDepth = 0;
    const hasFile = ({ dataTransfer }) => [...(dataTransfer?.types ?? [])].includes('Files');
    const showDropping = (isShown) => {
        find('#strips-dropping').hidden = !isShown;
    };
    document.addEventListener('dragenter', (event) => {
        if (hasFile(event)) {
            dragDepth++;
            showDropping(!dialog.open && !isBusy);
        }
    });
    document.addEventListener('dragleave', (event) => {
        if (hasFile(event)) {
            dragDepth = Math.max(0, dragDepth - 1);
            showDropping(dragDepth > 0);
        }
    });
    document.addEventListener('dragover', (event) => hasFile(event) && event.preventDefault());
    document.addEventListener('drop', (event) => {
        if (!hasFile(event)) {
            return;
        }
        event.preventDefault();
        dragDepth = 0;
        showDropping(false);
        if (!dialog.open) {
            useFile(event.dataTransfer.files[0]);
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (isDirty()) {
            event.preventDefault();
        }
    });

    // ---------------------------------------------------------------- start

    find('#strips-limit').textContent = getSizeText();
    drawCut('box');
    find('[data-action="pick-color"]').hidden = !('EyeDropper' in window);
    find('#strips-date-formats').append(
        ...Object.entries(settings.dates).map(([format, { text: example }]) => {
            const button = createButton(example, '', nothing, '');
            button.dataset.dateValue = 'format:' + format;

            return button;
        })
    );
    find('#strips-date-colors').append(
        ...Object.entries(DATE_COLORS).map(([name, color]) => {
            const button = createButton('', '', nothing, 'strips-swatch');
            button.dataset.dateValue = 'color:' + color;
            button.style.setProperty('--color', color);
            button.title = text('color_' + name);
            button.setAttribute('aria-label', button.title);

            return button;
        })
    );
    (async () => {
        const id = decodeURIComponent(location.hash.slice(1));
        // Texts are measured with these fonts. Without them, only the view with the boxes is different.
        await Promise.allSettled(Object.values(DATE_FONTS).map((font) => document.fonts.load('100px ' + font)));
        await run(loadList);
        const design = designs.find((entry) => entry.id === id && entry.data && !entry.isSeasonal);
        if (design && !readDraft()) {
            openEditor(describeDesign(design));
        } else {
            showPage('list');
            drawList();
        }
    })();
});
