/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast stripsMath photoBoxes */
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
    const GUIDES = 'photobooth-strips-guides';
    const SHEET = 'two-up-sheet';
    const FULL = 'full-sheet';
    const KINDS = { 'single-strip': 'kind_strip', [SHEET]: 'kind_sheet', [FULL]: 'kind_full' };
    const OVERLAY = 'overlay';
    const CANVAS = {
        'single-strip': { width: 600, height: 1800 },
        [SHEET]: { width: 1200, height: 1800 }
    };
    // Settings of a design that has none of them, as in StripDesignService
    const CUT_GUIDE = { safeZone: 24 };
    const PRINT_CALIBRATION = { offsetX: 0, offsetY: 0, bleedScale: 100 };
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

    /**
     * Draws a design in its full size into an element. Elements are kept, so nothing flickers.
     * With a "boxColor", the boxes have this color in place of the sample photos.
     */
    const drawPicture = (picture, { canvas, slots, dates = [], renderLayer, url, boxColor = null }) => {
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
            const sample = boxColor ? null : getSample(slot.index);
            Object.assign(box.style, {
                background: boxColor ?? '',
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
                filter: math.FILTERS[slot.filter] ?? '',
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
    let folders = [];
    let foldersToken = '';
    let editor = null;

    const getName = (id) => designs.find((design) => design.id === id)?.name ?? id;
    const showPage = (name) =>
        all('[data-page]').forEach((page) => {
            page.hidden = page.dataset.page !== name;
        });

    const readDraft = () => {
        try {
            const draft = JSON.parse(localStorage.getItem(DRAFT));

            return [1, 2].includes(draft?.version) && Array.isArray(draft.state?.slots) ? draft : null;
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
        const wrong = entries.find(
            ({ data, enabled, used, isToday, waitsForPaper }) =>
                !data || (enabled && isToday && !used && !waitsForPaper)
        );
        let [icon, state, message] = ['fa-circle-minus', 'is-off', text('state_off')];
        if (wrong) {
            [icon, state, message] = [
                'fa-triangle-exclamation',
                'is-wrong',
                text('state_wrong', explain(wrong.reason ?? ''))
            ];
        } else if (entries.some(({ used }) => used)) {
            [icon, state, message] = ['fa-circle-check', 'is-used', text('state_used')];
        } else if (entries.some(({ waitsForPaper }) => waitsForPaper)) {
            const isFull = entries.some(({ data }) => data.sheetMode === FULL);
            [icon, state, message] = [
                'fa-clock',
                'is-waiting',
                text(isFull ? 'state_paper_full' : 'state_paper_strips')
            ];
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
        // A sideways design gets the width of an upright sheet.
        const scale = (height / 1800) * (data.canvas.width > data.canvas.height ? 2 / 3 : 1);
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

    const download = (id, only, version = '') =>
        run(async () => {
            const blob = await request('download', { id, only, version }, true);
            const link = create('a');
            link.href = URL.createObjectURL(blob);
            const extension = blob.type === 'image/jpeg' ? '.jpg' : '.png';
            link.download = `strip-${id}${only ? extension : '.zip'}`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);

            return link.download;
        });

    /** True if booths before version 1.4.0 cannot read the design file */
    const isNewer = ({ artwork, slots, cutGuide = CUT_GUIDE, printCalibration = PRINT_CALIBRATION }) =>
        artwork !== undefined ||
        slots.some(({ id }) => id) ||
        cutGuide.safeZone !== CUT_GUIDE.safeZone ||
        Object.entries(PRINT_CALIBRATION).some(([field, value]) => printCalibration[field] !== value);

    /** One design, or the versions of a seasonal one */
    const askDownload = (name, entries) => {
        const status = create('p', 'strips-download__status');
        status.setAttribute('role', 'status');
        const rows = entries.map((entry) => {
            const { id, data } = entry;
            const row = create('div', 'strips-download');
            const createLink = (label, icon, only, version = '', className = undefined) => {
                const button = createButton(
                    label,
                    icon,
                    async () => {
                        const file = await download(id, only, version);
                        if (file) {
                            status.replaceChildren(createIcon('fa-circle-check'), ' ' + text('downloaded', file));
                        }
                    },
                    className
                );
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
            // Older versions do not know the whole paper.
            if (isNewer(data) && data.sheetMode !== FULL) {
                words.append(createLink(text('download_older'), '', '', '2', 'strips-link strips-download__older'));
            }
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

    // ---------------------------------------------------------------- folders for guests

    const MAX_FOLDERS = 20;

    const saveFolders = (next) =>
        change(async () => {
            try {
                await request('folders', { folders: next, token: foldersToken });
            } catch (error) {
                throw ['stale', 'invalid'].includes(error.reason)
                    ? new RequestError('folders_' + error.reason, error.message)
                    : error;
            }
        }, 'folders_saved');

    /** @returns {Promise<string|null>} The new name, or null if nothing is to change */
    const askFolderName = async (title, old = '') => {
        const input = create('input');
        input.type = 'text';
        input.maxLength = 40;
        input.autocomplete = 'off';
        input.value = old;
        input.id = 'strips-folder-name';
        const label = create('label', '', text('folder_name'));
        label.htmlFor = input.id;
        const field = create('div', 'strips-row');
        field.append(label, input);
        const note = create('p', 'strips-found__warning', text('folder_name_used'));
        note.setAttribute('role', 'alert');
        const answer = ask({
            title,
            content: [field, note],
            buttons: [
                ['', text('cancel'), false],
                ['save', text('save'), true]
            ]
        });
        const button = dialog.querySelector('[data-answer="save"]');
        const read = () => input.value.trim();
        const update = () => {
            const isUsed = folders.some(({ name }) => name !== old && name.toLowerCase() === read().toLowerCase());
            note.hidden = !isUsed;
            button.disabled = isUsed || read() === '';
        };
        input.addEventListener('input', update);
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                button.click();
            }
        });
        update();
        input.focus();
        input.select();

        return (await answer) === 'save' && read() !== old ? read() : null;
    };

    const addFolder = async () => {
        const name = await askFolderName(text('folder_new'));
        if (name) {
            saveFolders([...folders, { name, designs: [] }]);
        }
    };

    /** Folders to start with. Staff see their names on the button. */
    const getStartFolders = () => [
        { name: text('folder_plain'), designs: designs.filter(({ isSeasonal }) => !isSeasonal).map(({ id }) => id) },
        ...getSeasons().map(([season, entries]) => ({
            name: text('season_' + season),
            designs: entries.map(({ id }) => id)
        }))
    ];

    /** The versions of a seasonal design are in one folder. */
    const createFolderChoice = (name, ids) => {
        const field = create('label', 'strips-folder-choice');
        const select = create('select');
        select.setAttribute('aria-label', text('folder_choice', name));
        select.dataset.focus = 'folder-of:' + ids[0];
        select.append(
            new Option(text('folder_no'), ''),
            ...folders.map((folder) => new Option(folder.name, folder.id))
        );
        select.value = folders.find((folder) => ids.some((id) => folder.designs.includes(id)))?.id ?? '';
        select.addEventListener('change', () =>
            saveFolders(
                folders.map((folder) => ({
                    ...folder,
                    designs: [
                        ...folder.designs.filter((id) => !ids.includes(id)),
                        ...(folder.id === select.value ? ids : [])
                    ]
                }))
            )
        );
        field.append(createIcon('fa-folder'), create('span', '', text('folder')), select);
        field.hidden = folders.length === 0;

        return field;
    };

    const createFolder = (folder, position) => {
        const { id, name } = folder;
        // As on the cards: the versions of a seasonal design count as one.
        const looks = new Map(
            folder.designs
                .map((design) => designs.find((entry) => entry.id === design))
                .filter(Boolean)
                .map((entry) => [entry.isSeasonal && entry.data?.group ? 'group:' + entry.data.group : entry.id, entry])
        );
        const isShown = folder.designs.some((design) => designs.find((entry) => entry.id === design)?.used);
        const row = create('li', 'strips-folder');
        row.dataset.id = id;

        const pictures = create('div', 'strips-folder__pictures');
        pictures.setAttribute('aria-hidden', 'true');
        const drawn = [...looks.values()].filter(({ data }) => data);
        pictures.append(...drawn.slice(0, 4).map((entry) => createPreview(entry, 66)));
        if (!drawn.length) {
            pictures.append(createIcon('fa-folder-open'));
        }

        const words = create('div', 'strips-folder__words');
        const count = looks.size;
        words.append(create('h3', '', name));
        if (count) {
            const state = create('p', 'strips-folder__state' + (isShown ? ' is-used' : ''));
            state.append(
                createIcon(isShown ? 'fa-circle-check' : 'fa-circle-minus'),
                create('span', '', text(isShown ? 'folder_today' : 'folder_hidden'))
            );
            words.append(
                create('p', '', count === 1 ? text('folder_designs_one') : text('folder_designs_some', String(count))),
                state
            );
        } else {
            words.append(create('p', '', text('folder_empty')));
        }

        const createArrow = (direction, step) => {
            const button = createButton('', 'fa-arrow-' + direction, () => {
                const next = [...folders];
                next.splice(position + step, 0, ...next.splice(position, 1));
                saveFolders(next);
            });
            button.title = text('folder_' + direction, name);
            button.setAttribute('aria-label', button.title);
            button.dataset.focus = `${direction}:${id}`;
            button.disabled = !folders[position + step];

            return button;
        };
        const rename = createButton(text('folder_rename'), 'fa-pen', async () => {
            const next = await askFolderName(text('folder_rename_title', name), name);
            if (next) {
                saveFolders(folders.map((entry) => (entry.id === id ? { ...entry, name: next } : entry)));
            }
        });
        rename.dataset.focus = 'rename:' + id;
        const remove = createButton(text('delete'), 'fa-trash', async () => {
            const answer = await ask({
                title: text('folder_delete_title', name),
                content: text('folder_delete_text'),
                buttons: [
                    ['', text('cancel'), false],
                    ['delete', text('delete'), true]
                ]
            });
            if (answer === 'delete') {
                saveFolders(folders.filter((entry) => entry.id !== id));
            }
        });
        const buttons = create('div', 'strips-folder__buttons');
        buttons.append(createArrow('up', -1), createArrow('down', 1), rename, remove);
        [rename, remove].forEach((button) =>
            button.setAttribute('aria-label', button.textContent.trim() + ': ' + name)
        );
        row.append(pictures, words, buttons);

        return row;
    };

    const drawFolders = () => {
        const isEmpty = folders.length === 0;
        find('#strips-folders').hidden = designs.length === 0;
        const start = find('[data-action="start-folders"]');
        start.hidden = !isEmpty;
        start.querySelector('span').textContent = text(
            'folders_start',
            getStartFolders()
                .map(({ name }) => name)
                .join(', ')
        );
        const isFull = folders.length >= MAX_FOLDERS;
        const add = find('[data-action="new-folder"]');
        add.disabled = isFull;
        find('#strips-folders-text').textContent =
            text(isEmpty ? 'folders_none' : 'folders_text') +
            (isFull ? ' ' + text('folders_full', String(MAX_FOLDERS)) : '');
        find('#strips-folders-list').replaceChildren(...folders.map(createFolder));

        // As in the menu for guests
        const used = designs.filter((design) => design.used).map(({ id }) => id);
        const shown = folders
            .filter((folder) => folder.designs.some((id) => used.includes(id)))
            .map(({ name }) => name);
        if (used.some((id) => !folders.some((folder) => folder.designs.includes(id)))) {
            shown.push(text('folder_more'));
        }
        const state = find('#strips-folders-state');
        state.hidden = isEmpty;
        state.textContent = shown.length > 1 ? text('folders_today', shown.join(', ')) : text('folders_too_few');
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
        body.append(
            switches,
            createFolderChoice(
                name,
                entries.map(({ id }) => id)
            ),
            actions
        );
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

    /** Seasons with their designs, without empty ones */
    const getSeasons = () =>
        SEASONS.map((season) => [
            season,
            designs.filter(({ id, isSeasonal }) => isSeasonal && id.split('-')[0] === season)
        ]).filter(([, entries]) => entries.length);

    const drawSeasonal = () => {
        find('#strips-seasonal').hidden = !designs.some(({ isSeasonal }) => isSeasonal);
        find('#strips-seasons').replaceChildren(
            ...getSeasons().map(([season, entries]) => createSeason(season, entries))
        );
    };

    // ---------------------------------------------------------------- own designs

    /** Designs with items that can be changed one by one, see templates.js */
    const openTemplateEditor = (id) => location.assign('../templates/?id=' + encodeURIComponent(id));

    const createCard = (design) => {
        const { id, name, enabled, token, data, season } = design;
        const card = create('article', 'strips-card');
        card.dataset.id = id;
        const preview = create('button', 'strips-card__preview');
        preview.type = 'button';
        preview.setAttribute('aria-label', text('edit') + ': ' + name);
        const edit = () => (data.artwork ? openTemplateEditor(id) : openDesign(design));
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
            const kind = text(KINDS[data.sheetMode]);
            body.append(create('p', '', `${countText(data.shotCount)}, ${kind}`));
            if (data.group) {
                body.append(create('p', 'strips-hint', text('in_group', data.group)));
            }
        }
        if (data) {
            body.append(createDates(season));
        }
        body.append(createState([design]), createFolderChoice(name, [id]));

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
            // The picture of the Template Editor belongs to its items.
            if (data.templateImage && !data.artwork) {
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
        const focused = document.activeElement?.dataset?.focus;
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
        drawFolders();
        drawSeasonal();
        if (focused) {
            // The buttons are new. At the end of the list, an arrow is off.
            const next = focused.replace(/^(up|down):/, (match, direction) => (direction === 'up' ? 'down:' : 'up:'));
            [focused, next, 'new-folder']
                .map((name) => find(`[data-focus="${CSS.escape(name)}"]:enabled`))
                .find(Boolean)
                ?.focus();
        }
        const draft = readDraft();
        find('#strips-draft').hidden = !draft;
        if (draft) {
            find('#strips-draft p').textContent = text('draft', draft.name || text('new_design'));
        }
    };

    const loadList = async () => {
        ({ designs, folders = [], foldersToken = '' } = await request('list'));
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
        const kind = text(KINDS[data.sheetMode]);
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
        const found = await sendFile(file, 'import', async ({ picture: imported }) => {
            // Staff see the result before anything is saved, so the photo areas of Canva are cleared at once.
            const picture =
                imported.source === 'frames' && data.renderLayer === OVERLAY
                    ? (await request('cut', { picture: imported.name, mode: 'frames' })).picture
                    : imported;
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
                slots: picture.slots.map(math.createSlot),
                dates: [],
                isDateTwin: picture.sheetMode === SHEET
            },
            saved: null,
            suggested: picture.renderLayer
        });
        if (picture.source === 'holes') {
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
    const guideLayer = create('div', 'strips-guides');
    const boxLayer = create('div', 'strips-boxes');
    const lineLayer = create('div', 'strips-lines');
    guideLayer.append(cutLine);
    sheet.append(picture, guideLayer, boxLayer, lineLayer);

    const look = photoBoxes.load();
    // Without its photo, nobody could see how it moves.
    const arePhotosShown = () => look.photos || editor.mode === 'photo';
    const drawLook = () => {
        press(find('[data-action="photos"]'), arePhotosShown());
        find('#strips-photo-hint').hidden = arePhotosShown();
        find('#strips-look').hidden = editor.state.slots.length === 0;
        find('#strips-look-color').value = look.color;
        all('#strips-look-colors button').forEach((button) => press(button, button.dataset.color === look.color));
    };
    const setLook = (changes) => {
        Object.assign(look, changes);
        photoBoxes.save(look);
        // Draws, too. Boxes without photos can only be moved themselves.
        setMode(look.photos ? editor.mode : 'box');
    };

    const isSheet = () => editor.state.sheetMode === SHEET;
    const getSlot = () => editor.state.slots[editor.selected] ?? null;
    const getPartner = () => math.findPartner(editor.state.slots, editor.selected);
    // New boxes come in pairs as long as all boxes are linked.
    const isPaired = () => isSheet() && math.getLinkState(editor.state.slots) === 'all';
    const getDates = () => math.expandDates(editor.state.dates, editor.state.isDateTwin);
    // Each strip of a sheet can have its own date.
    const getDateHalf = () => (isSheet() && !editor.state.isDateTwin ? editor.dateHalf : 0);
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
            schemaVersion: 3,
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
            slots: state.slots,
            ...(state.dates.length ? { dates: getDates() } : {}),
            cutGuide: state.cutGuide,
            printCalibration: state.printCalibration
        };
    };

    // Name and group may be unfinished, and they do not change the picture.
    const getPreviewData = () => {
        const data = getData();
        delete data.name;
        delete data.group;

        return data;
    };

    /** Unsaved work can be from an older version of the page. */
    const completeState = (state) => {
        const { isTwin, ...rest } = state;
        // Up to version 1.3.0, equal strips had only the boxes of the left one.
        const old =
            isTwin === undefined ? {} : { isDateTwin: isTwin, ...(isTwin && { slots: math.toSheet(state.slots) }) };

        return {
            dates: [],
            isDateTwin: false,
            cutGuide: CUT_GUIDE,
            printCalibration: PRINT_CALIBRATION,
            ...rest,
            ...old
        };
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
        const complete = completeState(state);
        editor = {
            id,
            token,
            name,
            enabled,
            group,
            season,
            state: complete,
            saved: null,
            // For "Start again"
            first: JSON.parse(JSON.stringify(reset ? completeState(reset) : complete)),
            history: math.createHistory(complete),
            selected: state.slots.length ? 0 : -1,
            tab: 'photos',
            date: 0,
            dateHalf: 0,
            mode: 'box',
            zoom: 1,
            suggested,
            // What the server found in the picture of a saved design
            found: null,
            hiddenGuide: '',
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
                .then(({ source, slots: found }) => {
                    opened.suggested = source === 'holes' ? OVERLAY : 'underlay';
                    opened.found = { name: state.picture.name, source, slots: found };
                    if (editor === opened) {
                        refresh();
                    }
                })
                .catch(nothing);
        }
    };

    const describeDesign = ({ id, token, name, enabled, data, templateUrl, original, originalUrl }) => {
        const slots = data.slots.map(math.createSlot);
        const isTwoUp = data.sheetMode === SHEET;
        const dates = data.dates ?? [];
        const twinDates = isTwoUp ? math.findTwinDates(dates) : null;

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
                slots: isTwoUp ? math.linkTwins(slots) : slots,
                dates: twinDates ?? dates,
                isDateTwin: twinDates !== null,
                cutGuide: data.cutGuide ?? CUT_GUIDE,
                printCalibration: data.printCalibration ?? PRINT_CALIBRATION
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
        setSlots(math.changeSlot(editor.state.slots, editor.selected, changes), key);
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
            writeDraft({ version: 2, id, token, name, enabled, group, season, state, saved: before, reset: first });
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
        const { slots } = state;
        scale = math.getScale(stage.clientWidth - 32, stage.clientHeight - 32, canvas, zoom);
        sheet.style.width = canvas.width * scale + 'px';
        sheet.style.height = canvas.height * scale + 'px';
        drawPicture(picture, {
            canvas,
            slots,
            dates: getDates(),
            renderLayer: cut ? OVERLAY : state.renderLayer,
            url: (cut ?? state.picture)?.url,
            boxColor: arePhotosShown() ? null : look.color
        });
        picture.style.transform = `scale(${scale})`;
        drawGuides();
        // The edges of the holes would be hidden under the boxes.
        boxLayer.hidden = cut !== null;
        stage.dataset.mode = mode;
        // The photos would hide what staff should compare the boxes with.
        const isComparing = mode === 'box' && isFrameStepOpen();
        stage.classList.toggle('is-comparing', isComparing);
        stage.classList.toggle('has-numbers', !arePhotosShown() && !isComparing);
        stage.style.setProperty('--box', look.color);
        stage.style.setProperty('--number', photoBoxes.getNumberColor(look.color));
        drawLook();

        const isDate = editor.tab === 'date';
        const partner = getPartner();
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
                        ...(key === 'date'
                            ? []
                            : [create('span', 'strips-box__number'), createIcon('fa-link strips-box__link')]),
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
            slots.length,
            (own) => !isDate && own === selected,
            (box, slot) => {
                const isLinked = Boolean(slot.linkedSlotId);
                const side = isSheet() ? ', ' + text(math.getHalf(slot) ? 'side_right' : 'side_left') : '';
                box.setAttribute(
                    'aria-label',
                    text('box_label', String(slot.index)) + side + (isLinked ? ', ' + text('linked') : '')
                );
                box.firstChild.textContent = slot.index;
                box.style.setProperty('--size', Math.min(slot.w, slot.h) * scale * 0.45 + 'px');
                box.classList.toggle('is-linked', isLinked);
                box.classList.toggle('is-partner', !isDate && slots[partner] === slot);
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

    const areGuidesOn = () => find('[data-action="guides"]').getAttribute('aria-pressed') === 'true';
    const getCorrection = () =>
        math.addCorrections(settings.print, editor.state.printCalibration, settings.printLimits);
    /** The cut, the safe zone, and what a correction of the print cuts off. They are never printed. */
    const drawGuides = () => {
        const isOn = areGuidesOn();
        const canvas = CANVAS[editor.state.sheetMode];
        const { safeZone } = editor.state.cutGuide;
        const createArea = (name, { x, y, w, h }) => {
            const area = create('span', 'strips-guide strips-guide--' + name);
            Object.assign(area.style, {
                left: x * scale + 'px',
                top: y * scale + 'px',
                width: w * scale + 'px',
                height: h * scale + 'px'
            });

            return area;
        };
        const lost = isOn ? math.getLostParts(canvas, getCorrection()) : [];
        const safe = (isOn && safeZone ? (isSheet() ? [0, math.HALF] : [0]) : []).map((left) => ({
            x: left + safeZone,
            y: safeZone,
            w: math.HALF - 2 * safeZone,
            h: math.HEIGHT - 2 * safeZone
        }));
        cutLine.hidden = !isOn || !isSheet();
        guideLayer.replaceChildren(
            ...lost.map((area) => createArea('lost', area)),
            ...safe.map((area) => createArea('safe', area)),
            cutLine
        );
        find('#strips-legend').hidden = !isOn;
        find('[data-legend="cut"]').hidden = !isSheet();
        find('[data-legend="safe"]').hidden = !safeZone;
        find('[data-legend="lost"]').hidden = lost.length === 0;
    };

    const drawLines = ({ x, y } = { x: [], y: [] }) => {
        lineLayer.replaceChildren(
            ...x.map((line) => {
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
        ...(kind === 'dates'
            ? { limits: math.DATE_LIMITS }
            : { canChangeHalf: isSheet() && math.findPartner(editor.state.slots, selected) < 0 })
    });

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
            all: editor.state[kind],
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
        const { kind, position, handle, start, all: before } = drag;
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
        // From the beginning of the drag, so that nothing adds up for the linked box
        editor.state[kind] =
            kind === 'slots'
                ? math.changeSlot(before, position, box)
                : before.map((other, place) => (place === position ? box : other));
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
        const { isMoving, kind, all: before } = drag;
        drag = null;
        drawLines();
        if (!isMoving) {
            return;
        }
        if (event.type === 'pointercancel') {
            editor.state[kind] = before;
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
        const { safeZone } = editor.state.cutGuide;
        const isNear = math.isNearEdge(slot, safeZone);
        find('#strips-near').hidden = !isNear;
        find('#strips-near span').textContent = isNear ? text('near_edge', formatMillimeters(safeZone)) : '';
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
        find('#strips-date-twin-row').hidden = !isSheet();
        find('#strips-date-twin').checked = editor.state.isDateTwin;
        find('#strips-date-sides').hidden = !isSheet() || editor.state.isDateTwin;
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
        const { slots, renderLayer } = state;
        const slot = getSlot();
        const count = math.countPhotos(slots);
        find('#strips-start').hidden = slots.length > 0;
        find('#strips-count').hidden = slots.length === 0;
        find('#strips-count').textContent = text('guests_take', countText(count));
        const links = math.getLinkState(slots);
        find('#strips-links-row').hidden = !isSheet() || slots.length === 0;
        find('#strips-links').checked = links === 'all';
        find('#strips-links').indeterminate = links === 'some';
        find('#strips-links-text').textContent = text('links_' + links);
        find('#strips-box').hidden = !slot;
        find('#strips-no-box').hidden = slot !== null || slots.length === 0;
        if (slot) {
            const side = isSheet() ? text(math.getHalf(slot) ? 'side_right' : 'side_left') : '';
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
            const isLinked = getPartner() >= 0;
            const linkButton = find('[data-action="link"]');
            find('#strips-link-row').hidden = !isSheet();
            press(linkButton, isLinked);
            linkButton.querySelector('.fa').className = 'fa ' + (isLinked ? 'fa-link' : 'fa-link-slash');
            linkButton.lastElementChild.textContent = text(isLinked ? 'linked' : 'link');
            find('#strips-link-text').textContent = text(isLinked ? 'linked_text' : 'link_text');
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
        find('[data-action="add"]').disabled = !math.canAdd(slots, isPaired());
        find('[data-action="duplicate"]').disabled = !math.canAdd(slots, getPartner() >= 0);
        find('[data-action="suggest"]').disabled = !state.picture;
        find('[data-action="smaller"]').disabled = editor.zoom <= 1;
        find('[data-action="larger"]').disabled = editor.zoom >= 4;
        drawGroup();
        drawDatePanel();
        drawFound();
        drawAdvanced();
    };

    // ---------------------------------------------------------------- what was found in the picture

    const getFound = () => {
        const { picture: current } = editor.state;
        if (!current) {
            return { source: null };
        }

        return current.source === undefined && editor.found?.name === current.name ? editor.found : current;
    };
    const hasFrames = () => getFound().source === 'frames';
    // Staff have not said yet what to do with the frames.
    const isFrameStepOpen = () => hasFrames() && editor.hiddenGuide !== editor.state.picture.name;

    /** The next step after an import: clear the photo areas, look, and save */
    const drawFound = () => {
        const { state } = editor;
        const card = find('#strips-found');
        const { slots: found = [], problem, front, cutLine: line, areFramesCut } = getFound();
        const isNew = isDirty() && editor.hiddenGuide !== state.picture?.name;
        let kind = '';
        if (isFrameStepOpen()) {
            kind = 'frames';
        } else if (isNew && areFramesCut && state.renderLayer === OVERLAY) {
            kind = 'done';
        } else if (isNew && problem && state.slots.length === 0) {
            kind = 'problem';
        }
        const words = [];
        if (kind === 'frames') {
            words.push(text('frames_text'));
        } else if (kind === 'done') {
            words.push(text('frames_done_text'));
        } else if (kind === 'problem') {
            words.push(text('problem_' + problem), text('problem_place'));
        }
        const isFrontKnown = ['frames', 'done'].includes(kind);
        if (isFrontKnown && front === 'kept') {
            words.push(text('front_kept'));
        }
        const isLost = isFrontKnown && front === 'lost';
        const lineText =
            isNew && kind !== 'done' && line && !(line.isStraight && line.isCentered)
                ? text(line.isStraight ? 'line_beside' : 'line_not_straight', String(line.top), String(line.bottom))
                : '';
        card.hidden = kind === '' && lineText === '';
        card.dataset.kind = kind || 'line';
        card.querySelector('.strips-found__icon').className =
            'strips-found__icon fa ' +
            ({ frames: 'fa-wand-magic-sparkles', done: 'fa-circle-check' }[kind] ?? 'fa-circle-info');
        find('#strips-found-title').textContent =
            {
                frames: text('frames_title', String(found.length)),
                done: text('frames_done_title'),
                problem: text('problem_title')
            }[kind] ?? text('line_title');
        find('#strips-found-text').replaceChildren(...words.map((item) => create('p', '', item)));
        find('#strips-found-lost').hidden = !isLost;
        find('#strips-found-lost span').textContent = isLost
            ? text(kind === 'done' ? 'front_lost_done' : 'front_lost')
            : '';
        find('#strips-found-line').hidden = !lineText;
        find('#strips-found-line').textContent = lineText;
        card.querySelector('[data-action="cut-frames"]').hidden = kind !== 'frames';
        card.querySelector('[data-action="save"]').hidden = kind !== 'done';
        find('[data-action="hide-found"]').textContent = text(kind === 'frames' ? 'frames_later' : 'close');
        find('#strips-cut-frames').hidden = !hasFrames();
    };

    // ---------------------------------------------------------------- safe zone and correction of the print

    // 300 pixels for an inch
    const formatMillimeters = (pixels) =>
        (pixels * 0.0846667).toLocaleString(getLocale(), { maximumFractionDigits: 1 }) + ' mm';
    const drawAdvanced = () => {
        const { cutGuide, printCalibration } = editor.state;
        const values = { ...cutGuide, ...printCalibration };
        all('[data-advanced]').forEach((input) => {
            const field = input.dataset.advanced;
            input.value = values[field];
            const words = input.closest('label').querySelector('small');
            if (field === 'offsetX' || field === 'offsetY') {
                const way = { offsetX: ['left', 'right'], offsetY: ['up', 'down'] }[field][Number(values[field] > 0)];
                words.textContent = values[field]
                    ? text('print_' + way, formatMillimeters(Math.abs(values[field])))
                    : text('print_none');
            } else if (field === 'safeZone') {
                words.textContent = formatMillimeters(values[field]);
            }
        });
        const isPrinterCorrected = Object.entries(PRINT_CALIBRATION).some(
            ([field, value]) => settings.print[field] !== value
        );
        find('#strips-printer').textContent = text(isPrinterCorrected ? 'printer_corrected' : 'printer_plain');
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
        // "picture" as guests see it, or "sheet" as it goes to the printer
        let view = 'picture';
        let timer;
        let isDrawing = false;
        let duration = 0;

        const isOpen = () => root.classList.contains('has-preview');
        // The name and the group do not change the picture.
        const getKey = () => view + JSON.stringify(editor.state);
        const setView = (value) => {
            view = value;
            all('[data-preview]').forEach((item) => press(item, item.dataset.preview === value));
        };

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
                const blob = await request(
                    'preview',
                    { data: getPreviewData(), ...(view === 'sheet' ? { sheet: '1' } : {}) },
                    true
                );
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
            state.textContent = text(view === 'sheet' ? 'preview_current_sheet' : 'preview_current');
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
            open: () => toggle(true),
            show: (value) => {
                setView(value);
                toggle(true);
            },
            reset: () => {
                shown = null;
                setView('picture');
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

    const askLink = () =>
        ask({
            title: text('links_title'),
            content: text('links_question'),
            buttons: [
                ['', text('cancel'), false],
                ['link', text('links_yes'), true]
            ]
        });
    const setLinks = async (isOn) => {
        if (!isOn) {
            setSlots(math.unlink(editor.state.slots));

            return;
        }
        const { slots, isLossy } = math.linkAll(editor.state.slots);
        if (isLossy && (await askLink()) !== 'link') {
            drawPanel();

            return;
        }
        setSlots(slots);
        if (math.getLinkState(slots) !== 'all') {
            toast(text('links_full'), 'isError', 6000);
        }
    };

    const setDateTwin = async (isOn) => {
        const { state } = editor;
        if (!isOn) {
            commit({ isDateTwin: false, dates: getDates() });

            return;
        }
        const { dates, isLossy } = math.makeTwinDates(state.dates);
        if (isLossy) {
            const answer = await ask({
                title: text('date_twin_title'),
                content: text('date_twin_text'),
                buttons: [
                    ['', text('cancel'), false],
                    ['twin', text('date_twin_yes'), true]
                ]
            });
            if (answer !== 'twin') {
                find('#strips-date-twin').checked = false;

                return;
            }
        }
        commit({ isDateTwin: true, dates });
    };

    const replacePicture = (next) => {
        const { state } = editor;
        const changes = { picture: next, renderLayer: next.renderLayer, sheetMode: next.sheetMode };
        if (state.slots.length === 0) {
            changes.slots = next.slots.map(math.createSlot);
        } else if (next.sheetMode !== state.sheetMode) {
            // From a strip to a sheet with two of them, or only the left half of a sheet
            changes.slots = next.sheetMode === SHEET ? math.toSheet(state.slots) : math.toStrip(state.slots);
        }
        if (next.sheetMode !== state.sheetMode) {
            changes.isDateTwin = next.sheetMode === SHEET;
            changes.dates = math.convertDates(
                state.dates,
                { isTwin: state.isDateTwin },
                { isTwin: changes.isDateTwin, isSheet: next.sheetMode === SHEET }
            );
        }
        editor.suggested = next.renderLayer;
        if (changes.slots) {
            editor.selected = changes.slots.length ? 0 : -1;
        }
        const isCovered =
            state.slots.length > 0 &&
            state.renderLayer === OVERLAY &&
            next.renderLayer !== OVERLAY &&
            next.source !== 'frames';
        commit(changes);
        if (isCovered) {
            ask({ title: text('replaced'), content: text('covered') });
        } else {
            toast(text('replaced'));
        }
    };

    /** @returns {Promise<false|{design: object, isNew: boolean}>} */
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
        if (isFrameStepOpen()) {
            const choice = await ask({
                title: text('frames_save_title'),
                content: text('frames_save_text'),
                buttons: [
                    ['', text('cancel'), false],
                    ['keep', text('frames_later'), false],
                    ['cut', text('frames_save_yes'), true]
                ]
            });
            if (choice === '' || (choice === 'cut' && !(await cutFrames()))) {
                return false;
            }
            if (choice === 'keep') {
                editor.hiddenGuide = editor.state.picture.name;
            }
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

        return { design, isNew };
    };

    /** Back to all designs, which show the new one. So nobody edits on with the old addresses of its pictures. */
    const showSaved = async ({ design, isNew }) => {
        writeDraft(null);
        await showList();
        find(`[data-id="${CSS.escape(design.id)}"]`)?.scrollIntoView({ block: 'nearest' });
        const used = designs.filter((entry) => entry.used).length;
        if (design.enabled && !design.isToday) {
            toast(text('saved_waiting', getDayText(design.season.from)), 'isSuccess', 5000);
        } else if (design.enabled && !design.used && !design.waitsForPaper) {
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
    };

    const saveAndClose = async () => {
        const saved = await save();
        if (saved) {
            await showSaved(saved);
        }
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
            if (answer === 'save') {
                await saveAndClose();
            }
            if (answer !== 'leave') {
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
        const kind = getCutKind();
        const { state } = editor;
        const { slots } = state;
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

    /** Makes exactly the empty photo frames of Canva see-through. */
    const cutFrames = async () => {
        const { picture: before, slots } = editor.state;
        const opened = editor;
        let isGone = false;
        const answer = await run(async () => {
            try {
                return await request('cut', { picture: before.name, id: editor.id ?? '', mode: 'frames' });
            } catch (error) {
                if (error.reason !== 'no_area') {
                    throw error;
                }
                isGone = true;

                return undefined;
            }
        });
        if (isGone) {
            await ask({ title: text('error_title'), content: text('frames_gone') });
        }
        if (!answer || editor !== opened) {
            return false;
        }
        const { picture: next } = answer;
        const old = (before.slots ?? editor.found?.slots ?? []).map(({ x, y, w, h }) => [x, y, w, h].join());
        commit({
            picture: { ...next, areFramesCut: true },
            renderLayer: OVERLAY,
            // The new boxes go a bit under the edge of the artwork. Boxes that staff have moved stay.
            slots: slots.map((slot) => {
                const place = next.slots[old.indexOf([slot.x, slot.y, slot.w, slot.h].join())];

                return place ? { ...slot, x: place.x, y: place.y, w: place.w, h: place.h } : slot;
            })
        });
        editor.suggested = OVERLAY;
        setMode('box');
        preview.open();

        return true;
    };

    const suggest = async () => {
        const answer = await run(() => request('suggest', { picture: editor.state.picture.name, id: editor.id ?? '' }));
        if (!answer) {
            return;
        }
        if (answer.shotCount === 0) {
            await ask({
                title: text('suggest'),
                content: [text('problem_' + (answer.problem ?? 'none')), text('problem_place')]
            });

            return;
        }
        const slots = answer.slots.map(math.createSlot);
        const { state } = editor;
        const isHoles = answer.source === 'holes';
        editor.selected = 0;
        editor.suggested = isHoles ? OVERLAY : 'underlay';
        editor.found = { name: state.picture.name, ...answer };
        editor.hiddenGuide = '';
        commit({ slots, renderLayer: isHoles ? OVERLAY : 'underlay' });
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
        'new-folder': addFolder,
        'start-folders': async () => {
            await saveFolders(getStartFolders());
            find('[data-action="new-folder"]').focus();
        },
        replace: () => chooseFile(usePicture),
        close,
        save: saveAndClose,
        print,
        cut,
        'cut-frames': cutFrames,
        'hide-found': () => {
            editor.hiddenGuide = editor.state.picture?.name ?? '';
            refresh();
        },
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
            const { slots } = editor.state;
            const next = math.addSlot(slots, editor.selected < 0 ? undefined : editor.selected, isPaired());
            editor.selected = slots.length;
            setSlots(next);
        },
        duplicate: () => {
            const { slots } = editor.state;
            const next = math.duplicateSlot(slots, editor.selected);
            editor.selected = slots.length;
            setSlots(next);
            toast(text('duplicated', String(next[editor.selected].index)));
        },
        remove: () => {
            const slots = math.removeSlot(editor.state.slots, editor.selected);
            editor.selected = Math.min(editor.selected, slots.length - 1);
            setSlots(slots);
        },
        link: async () => {
            const { slots } = editor.state;
            if (getPartner() >= 0) {
                setSlots(math.unlink(slots, editor.selected));

                return;
            }
            const next = math.linkSlot(slots, editor.selected);
            if (next.isLossy && (await askLink()) !== 'link') {
                return;
            }
            setSlots(next.slots);
            if (next.slots === slots) {
                toast(text('links_full'), 'isError', 6000);
            }
        },
        guides: () => {
            const isOn = !areGuidesOn();
            press(find('[data-action="guides"]'), isOn);
            try {
                localStorage.setItem(GUIDES, isOn ? 'on' : 'off');
            } catch {
                // They are on again next time.
            }
            draw();
        },
        photos: () => setLook({ photos: !arePhotosShown() }),
        'show-sheet': () => preview.show('sheet'),
        'reset-print': () => commit({ printCalibration: PRINT_CALIBRATION }),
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
        const {
            action,
            mode,
            tab,
            even,
            photoValue,
            flip,
            cut: kind,
            dateValue,
            dateHalf,
            preview: view
        } = button.dataset;
        if (action) {
            actions[action]();
        } else if (mode) {
            setMode(mode);
        } else if (view) {
            preview.show(view);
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
            setSlots(math.createEvenSlots(Number(even), isSheet()));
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
                isSheet() && getPartner() < 0 && input.dataset.box === 'x'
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
    find('#strips-look-color').addEventListener('input', ({ target }) =>
        setLook({ color: target.value, photos: false })
    );
    find('#strips-filter').addEventListener('change', ({ target }) => changeSlot({ filter: target.value || null }));
    find('#strips-links').addEventListener('change', ({ target }) => setLinks(target.checked));
    find('#strips-date-twin').addEventListener('change', ({ target }) => setDateTwin(target.checked));
    all('[data-advanced]').forEach((input) =>
        input.addEventListener('change', () => {
            const field = input.dataset.advanced;
            const value = Number.parseFloat(input.value.replace(',', '.'));
            if (!Number.isNaN(value)) {
                const limited = Math.min(Number(input.max), Math.max(Number(input.min), value));
                const part = field === 'safeZone' ? 'cutGuide' : 'printCalibration';
                commit(
                    {
                        [part]: {
                            ...editor.state[part],
                            [field]: field === 'bleedScale' ? Math.round(limited * 10) / 10 : Math.round(limited)
                        }
                    },
                    'advanced-' + field
                );
            }
            drawAdvanced();
        })
    );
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
    try {
        press(find('[data-action="guides"]'), localStorage.getItem(GUIDES) !== 'off');
    } catch {
        // They are on.
    }
    find('#strips-look-colors').append(
        ...photoBoxes.COLORS.map((color) => {
            const button = createButton('', '', () => setLook({ color, photos: false }), 'strips-swatch');
            button.dataset.color = color;
            button.style.setProperty('--color', color);
            button.title = color;
            button.setAttribute('aria-label', `${text('boxes_color')}: ${color}`);

            return button;
        })
    );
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
