/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast stripsMath photoBoxes templateItems templateDraw */
/*
 * The Template Editor (admin/templates). templateItems.js has the items, and templateDraw.js draws them.
 *
 * A design is saved as a normal strip design: the browser draws the template, and api/strips.php checks and keeps it
 * together with the items. The booth uses only the template, the photo boxes, and the dates.
 */
$(function () {
    const root = document.getElementById('template');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const items = templateItems;
    const API = environment.publicFolders.api + '/strips.php';
    const DRAFT = 'photobooth-template-draft';
    const SAFE_ZONE = 24;
    const { COLORS } = photoBoxes;
    const ICONS = {
        photo: 'fa-camera',
        picture: 'fa-image',
        text: 'fa-font',
        date: 'fa-calendar-day',
        rect: 'fa-square',
        ellipse: 'fa-circle',
        qr: 'fa-qrcode'
    };

    const find = (selector) => root.querySelector(selector);
    const all = (selector) => [...root.querySelectorAll(selector)];
    const getText = (key) => settings.texts['template:' + key] ?? settings.texts['strips:' + key];
    const text = (key, ...values) =>
        values.reduce((result, value) => result.replace('%s', () => value), getText(key) ?? key);
    const create = (tag, className = '', content = null) => {
        const element = document.createElement(tag);
        element.className = className;
        if (content !== null) {
            element.textContent = content;
        }

        return element;
    };
    const createIcon = (name) => {
        const icon = create('i', 'fa ' + name);
        icon.setAttribute('aria-hidden', 'true');

        return icon;
    };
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
    const createTool = (label, icon, onClick) => {
        const button = createButton('', icon, onClick, 'template-tool');
        button.title = label;
        button.setAttribute('aria-label', label);

        return button;
    };
    const toast = (message, type = 'isSuccess', duration = 3500) => openToast(message, type, duration);

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '') {
            super(message);
            this.reason = reason;
        }
    }

    const send = async (action, fields, isFile) => {
        const isGet = ['get', 'list'].includes(action);
        const body = new FormData();
        Object.entries({ action, ...fields }).forEach(([key, value]) => {
            if (value !== null) {
                body.append(key, typeof value === 'object' && !(value instanceof Blob) ? JSON.stringify(value) : value);
            }
        });
        body.set(csrf.key, csrf.token);
        let response;
        let answer;
        try {
            response = await fetch(isGet ? `${API}?${new URLSearchParams({ action, ...fields })}` : API, {
                method: isGet ? 'GET' : 'POST',
                body: isGet ? undefined : body,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(90000)
            });
            answer = response.ok && isFile ? await response.blob() : await response.text();
        } catch (error) {
            throw new RequestError('offline', String(error));
        }
        if (response.ok && isFile) {
            return answer;
        }
        let data;
        try {
            data = JSON.parse(answer);
        } catch {
            throw new RequestError(response.status === 413 ? 'upload_limit' : 'server', 'HTTP ' + response.status);
        }
        if (!response.ok) {
            throw new RequestError(data.reason ?? 'server', data.error);
        }

        return data;
    };
    // The login may have changed the token. Nothing was done yet, so it is safe to send it again.
    const request = async (action, fields = {}, isFile = false) => {
        try {
            return await send(action, fields, isFile);
        } catch (error) {
            if (error.reason !== 'csrf' || !(await photoboothTools.refreshCsrfToken())) {
                throw error;
            }

            return send(action, fields, isFile);
        }
    };

    // ---------------------------------------------------------------- questions and errors

    const dialog = find('#template-dialog');
    let closeDialog = () => undefined;

    /** @returns {Promise<string>} Value of the button, or "" after Escape */
    const ask = ({ title, content = [], buttons = [['', text('ok'), true]] }) =>
        new Promise((resolve) => {
            closeDialog('');
            const heading = create('h2', '', title);
            heading.id = 'template-dialog-title';
            const bar = create('div', 'strips-dialog__buttons');
            const close = (value) => {
                closeDialog = () => undefined;
                if (dialog.open) {
                    dialog.close();
                }
                resolve(value);
            };
            closeDialog = close;
            dialog.onclose = () => {
                if (!dialog.open) {
                    closeDialog('');
                }
            };
            bar.append(
                ...buttons.map(([value, label, isMain]) => {
                    const className = 'strips-button' + (isMain ? '' : ' strips-button--plain');
                    const button = createButton(label, '', () => close(value), className);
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

    const showError = async (error) => {
        let content = getText('error_' + error.reason) ?? text('error_server');
        let title = text('error_title');
        if (error.reason === 'login' || error.reason === 'csrf') {
            title = text('error_login_title');
            const link = create('a', 'strips-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            content = [text('error_login'), link];
        } else if (error.reason === 'offline') {
            title = text('error_offline_title');
        } else if (error.reason === 'invalid') {
            const covered = /is not transparent where photo (\d+) shows/.exec(error.message);
            content = covered ? text('error_covered', covered[1]) : text('error_invalid', error.message);
        }
        photoboothTools.console.log('ERROR: Template editor: ' + error.reason, error.message);
        await ask({ title, content });
    };

    let isBusy = false;
    /** Runs a job that waits for the server. The page is locked until it has ended. */
    const run = async (job) => {
        if (isBusy) {
            return undefined;
        }
        isBusy = true;
        root.classList.add('is-busy');
        let failure;
        try {
            return await job();
        } catch (error) {
            failure = error instanceof RequestError ? error : new RequestError('server', String(error?.stack ?? error));
        } finally {
            isBusy = false;
            root.classList.remove('is-busy');
        }
        await showError(failure);

        return undefined;
    };

    // ---------------------------------------------------------------- pictures, fonts, codes

    const pictures = new Map();
    const codes = new Map();
    // Addresses of all pictures of this visit, also for undo
    const urls = {};
    const openImage = (url) =>
        new Promise((resolve) => {
            const image = new Image();
            image.addEventListener('load', () => resolve(image));
            image.addEventListener('error', () => resolve(null));
            image.src = url;
        });
    const samples = [];
    const assets = { pictures, codes, dates: settings.dates };
    let { ownFonts } = settings;
    const updateFonts = () =>
        templateDraw.setFonts({
            ...Object.fromEntries(Object.entries(settings.fonts).map(([key, font]) => [key, font.urls])),
            ...Object.fromEntries(Object.entries(ownFonts).map(([name, url]) => [name, [url]]))
        });
    const loadPicture = async (name) => {
        if (!pictures.has(name) && urls[name]) {
            const image = await openImage(urls[name]);
            if (image) {
                pictures.set(name, image);
            }
        }
    };
    const loadCode = async (link) => {
        if (link !== '' && !codes.has(link)) {
            const { rows } = await request('qr', { link });
            codes.set(link, rows);
        }
    };
    /** Everything that the items need before they can be drawn */
    const loadAssets = (list) =>
        Promise.all([
            templateDraw.loadFonts(list),
            ...list.filter(({ type }) => type === 'picture').map(({ picture }) => loadPicture(picture)),
            ...list.filter(({ type }) => type === 'qr').map(({ link }) => loadCode(link))
        ]);

    const chooseFile = (selector) =>
        new Promise((resolve) => {
            const input = find(selector);
            input.value = '';
            input.onchange = () => resolve(input.files[0] ?? null);
            input.oncancel = () => resolve(null);
            input.click();
        });

    // ---------------------------------------------------------------- the open design

    let editor = null;
    let zoom = 1;
    let scale = 1;
    let isSnapOn = true;
    let areGuidesOn = true;

    const getItem = () => editor.state.items.find(({ id }) => id === editor.selected) ?? null;
    const getContent = () =>
        JSON.stringify([editor.name.trim(), editor.enabled, editor.state.background, editor.state.items]);
    const isDirty = () => editor !== null && editor.saved !== getContent();

    const writeDraft = (draft) => {
        try {
            if (draft === null) {
                localStorage.removeItem(DRAFT);
            } else {
                localStorage.setItem(DRAFT, JSON.stringify(draft));
            }
        } catch {
            // Without storage, only the open page has the work.
        }
    };
    const boxes = photoBoxes.load();
    const readDraft = () => {
        try {
            const draft = JSON.parse(localStorage.getItem(DRAFT));

            return Array.isArray(draft?.state?.items) && items.CANVAS[draft.sheetMode] ? draft : null;
        } catch {
            return null;
        }
    };

    /** @param {string|null} key Changes with the same key right after each other are one step for undo. */
    const commit = (changes, key = null) => {
        editor.state = { ...editor.state, ...changes };
        editor.history.push(editor.state, key);
        refresh();
    };
    const setItems = (list, key = null) => commit({ items: list }, key);
    const changeItem = (changes, key = null) => {
        const item = getItem();
        const list = editor.state.items.map((other) =>
            other.id === item.id
                ? items.constrain(templateDraw.fitText({ ...item, ...changes }), editor.sheetMode)
                : other
        );
        setItems(list, key && key + item.id);
    };
    const travel = (direction) => {
        editor.state = editor.history[direction]();
        refresh();
    };
    const select = (id) => {
        editor.selected = id;
        refresh();
    };
    const changePhotoNumber = (index) => {
        // The number is free or has to be the next one, so guests never take a photo that nobody sees.
        const list = items.change(editor.state.items, editor.selected, { index }, editor.sheetMode);
        const used = [...new Set(list.filter(({ type }) => type === 'photo').map((item) => item.index))].sort(
            (a, b) => a - b
        );
        setItems(list.map((item) => (item.type === 'photo' ? { ...item, index: used.indexOf(item.index) + 1 } : item)));
    };

    // ---------------------------------------------------------------- drawing

    const stage = find('#template-stage');
    const view = find('#template-view');
    const selection = find('#template-selection');
    let isDrawing = false;

    const draw = () => {
        if (isDrawing) {
            return;
        }
        isDrawing = true;
        requestAnimationFrame(() => {
            isDrawing = false;
            if (editor) {
                const canvas = stage.querySelector('canvas');
                templateDraw.drawAll(
                    canvas,
                    editor.state,
                    editor.sheetMode,
                    { ...assets, samples: boxes.photos ? samples : [], boxColor: boxes.color },
                    Math.min(1, scale * window.devicePixelRatio)
                );
            }
        });
    };

    const place = (element, { x, y, w, h }) =>
        Object.assign(element.style, {
            left: x * scale + 'px',
            top: y * scale + 'px',
            width: w * scale + 'px',
            height: h * scale + 'px'
        });

    const drawSelection = () => {
        const item = getItem();
        selection.hidden = !item || item.hidden;
        if (selection.hidden) {
            return;
        }
        place(selection, item);
        selection.style.transform = `rotate(${item.rotation}deg)`;
        selection.classList.toggle('is-locked', item.locked);
        const isSmall = Math.min(item.w, item.h) * scale < 60;
        all('[data-handle]').forEach((handle) => {
            const { handle: name } = handle.dataset;
            handle.hidden =
                item.locked ||
                (name === 'turn' ? !items.canTurn(item) : name.length === 1 && (items.keepsRatio(item) || isSmall));
        });
    };

    const drawGuides = () => {
        const guides = find('#template-guides');
        guides.hidden = !areGuidesOn;
        const { width, height } = items.CANVAS[editor.sheetMode];
        const part = items.getPart(editor.sheetMode);
        const parts = [];
        for (let left = 0; left < width; left += part) {
            const zone = create('span', 'template-guides__zone');
            place(zone, {
                x: left + SAFE_ZONE,
                y: SAFE_ZONE,
                w: part - 2 * SAFE_ZONE,
                h: height - 2 * SAFE_ZONE
            });
            parts.push(zone);
            if (left > 0) {
                const cut = create('span', 'template-guides__cut');
                place(cut, { x: left, y: 0, w: 0, h: height });
                parts.push(cut);
            }
        }
        guides.replaceChildren(...parts);
    };

    const drawLines = ({ x, y } = { x: [], y: [] }) => {
        const { width, height } = items.CANVAS[editor.sheetMode];
        find('#template-lines').replaceChildren(
            ...x.map((left) => {
                const line = create('span');
                place(line, { x: left, y: 0, w: 0, h: height });

                return line;
            }),
            ...y.map((top) => {
                const line = create('span');
                place(line, { x: 0, y: top, w: width, h: 0 });

                return line;
            })
        );
    };

    const resizeView = () => {
        if (!editor || view.clientWidth === 0) {
            return;
        }
        const canvas = items.CANVAS[editor.sheetMode];
        scale = stripsMath.getScale(view.clientWidth - 64, view.clientHeight - 88, canvas, zoom);
        stage.style.width = canvas.width * scale + 'px';
        stage.style.height = canvas.height * scale + 'px';
        find('#template-zoom').textContent = Math.round(zoom * 100) + ' %';
        drawGuides();
        drawLines();
        drawSelection();
        draw();
    };

    const getHint = () => {
        const { items: list } = editor.state;
        const { sheetMode } = editor;
        if (items.toDesign(list, sheetMode).slots.length === 0) {
            return text('hint_no_photo');
        }
        if (items.hasDateTwice(list, sheetMode)) {
            return text('hint_date_twice');
        }
        if (list.some(({ type, link, hidden }) => type === 'qr' && link === '' && !hidden)) {
            return text('hint_no_link');
        }
        const missing = list.find(({ type, font }) => type === 'text' && !settings.fonts[font] && !ownFonts[font]);
        if (missing) {
            return text('hint_font', missing.font);
        }

        return items.haveSharedSpace(list) ? text('hint_shared') : '';
    };

    /** Everything on the page that depends on the state */
    const refresh = () => {
        const { history, name, id, token, enabled, sheetMode, state, saved, data } = editor;
        find('[data-action="undo"]').disabled = !history.canUndo();
        find('[data-action="redo"]').disabled = !history.canRedo();
        find('#template-saved').textContent = text(isDirty() ? 'unsaved' : 'saved');
        all('[data-add]').forEach((button) => {
            const type = button.dataset.add === 'logo' ? 'picture' : button.dataset.add;
            button.disabled = !items.canAdd(state.items, type, sheetMode);
        });
        const hint = getHint();
        find('#template-hint').textContent = hint;
        find('#template-hint').hidden = hint === '';
        drawSelection();
        drawLayers();
        drawPanel();
        draw();
        if (isDirty()) {
            const pictureUrls = Object.fromEntries(
                state.items.filter(({ type }) => type === 'picture').map(({ picture }) => [picture, urls[picture]])
            );
            writeDraft({ id, token, name, enabled, sheetMode, state, saved, data, urls: pictureUrls });
        }
    };

    // ---------------------------------------------------------------- layers

    const getLabel = (item) => {
        if (item.type === 'photo') {
            return text('photo_number', String(item.index));
        }

        return (item.type === 'text' && item.text.replaceAll('\n', ' ').trim()) || text('type_' + item.type);
    };

    const drawLayers = () => {
        const { state, selected, sheetMode } = editor;
        find('#template-no-layers').hidden = state.items.length > 0;
        const position = state.items.findIndex(({ id }) => id === selected);
        const isFirst = position === state.items.length - 1;
        ['front', 'forward'].forEach((action) => {
            find(`[data-action="${action}"]`).disabled = position < 0 || isFirst;
        });
        ['backward', 'back_layer'].forEach((action) => {
            find(`[data-action="${action}"]`).disabled = position <= 0;
        });
        const { activeElement } = document;
        const focused = activeElement?.closest('#template-layers') ? activeElement.dataset.key : null;
        // The uppermost item is the first one.
        const rows = [...state.items].reverse().map((item) => {
            const row = create('li', item.id === selected ? 'is-selected' : '');
            row.dataset.item = item.id;
            const grip = create('span', 'template-layers__grip');
            grip.title = text('layer_drag');
            grip.append(createIcon('fa-grip-vertical'));
            const name = createButton(getLabel(item), ICONS[item.type], () => select(item.id), 'template-layers__name');
            name.setAttribute('aria-pressed', String(item.id === selected));
            const toggle = (field, icons, label) => {
                const button = createTool(text(label), icons, () =>
                    setItems(items.change(state.items, item.id, { [field]: !item[field] }, sheetMode))
                );
                button.setAttribute('aria-pressed', String(item[field]));

                return button;
            };
            row.classList.toggle('is-hidden', item.hidden);
            row.append(
                grip,
                name,
                toggle('hidden', item.hidden ? 'fa-eye-slash' : 'fa-eye', item.hidden ? 'show' : 'hide'),
                toggle('locked', item.locked ? 'fa-lock' : 'fa-lock-open', item.locked ? 'unlock' : 'lock')
            );
            row.querySelectorAll('button').forEach((button, number) => {
                button.dataset.key = item.id + '-' + number;
            });

            return row;
        });
        find('#template-layers').replaceChildren(...rows);
        if (focused) {
            find(`[data-key="${CSS.escape(focused)}"]`)?.focus();
        }
    };

    // A layer is dragged by its grip. The rest of the row can still be used to scroll.
    const layers = find('#template-layers');
    let layerDrag = null;
    const getLayerTarget = (y) => {
        const { bottom } = layers.getBoundingClientRect();
        const rows = [...layers.children];
        const next = rows.findIndex((row) => {
            const box = row.getBoundingClientRect();

            return y < box.top + box.height / 2;
        });

        return y > bottom || next < 0 ? rows.length : next;
    };
    layers.addEventListener('pointerdown', (event) => {
        const row = event.target.closest('.template-layers__grip')?.closest('li');
        if (!row || isBusy || event.button !== 0) {
            return;
        }
        event.preventDefault();
        layers.setPointerCapture(event.pointerId);
        layerDrag = { id: row.dataset.item, pointer: event.pointerId, start: [...layers.children].indexOf(row) };
        layerDrag.target = layerDrag.start;
        row.classList.add('is-dragged');
    });
    layers.addEventListener('pointermove', (event) => {
        if (layerDrag?.pointer !== event.pointerId) {
            return;
        }
        layerDrag.target = getLayerTarget(event.clientY);
        [...layers.children].forEach((row, number, { length }) => {
            row.classList.toggle('is-before', number === layerDrag.target);
            row.classList.toggle('is-after', number === length - 1 && layerDrag.target === length);
        });
    });
    const endLayerDrag = (event) => {
        if (layerDrag?.pointer !== event.pointerId) {
            return;
        }
        const { id, start, target } = layerDrag;
        layerDrag = null;
        editor.selected = id;
        // The list starts with the item in front. The dragged one leaves a gap.
        const row = target > start ? target - 1 : target;
        if (event.type === 'pointercancel' || row === start) {
            refresh();
        } else {
            setItems(items.moveTo(editor.state.items, id, editor.state.items.length - 1 - row));
        }
    };
    layers.addEventListener('pointerup', endLayerDrag);
    layers.addEventListener('pointercancel', endLayerDrag);

    // ---------------------------------------------------------------- settings of an item

    const panel = find('#template-panel');
    let panelKey = '';
    let fields = [];
    let toggles = [];

    let fieldNumber = 0;
    const addField = (label, input, read, className = '') => {
        fieldNumber += 1;
        input.id = 'template-field-' + fieldNumber;
        const row = create('div', 'template-field ' + className);
        const name = create('label', '', label);
        name.htmlFor = input.id;
        row.append(name, input);
        fields.push({ input, read });

        return row;
    };
    /** A number. "read" and "write" are for values that are shown in another way than they are kept. */
    const createNumber = (label, field, min, max, { step = 1, write = (value) => ({ [field]: value }) } = {}) => {
        const input = create('input');
        Object.assign(input, { type: 'number', min, max, step });
        input.addEventListener('change', () => {
            const value = input.valueAsNumber;
            if (!Number.isNaN(value)) {
                changeItem(write(Math.min(max, Math.max(min, value))), field);
            }
            drawPanel(true);
        });

        return addField(label, input, (item) => String(Math.round(item[field] * 10) / 10));
    };
    const createSlider = (label, field, min, max, step = 1) => {
        const input = create('input');
        Object.assign(input, { type: 'range', min, max, step });
        input.addEventListener('input', () => changeItem({ [field]: input.valueAsNumber }, field));

        return addField(label, input, (item) => String(item[field]));
    };
    const createSelect = (label, field, options, onChange = (value) => changeItem({ [field]: value })) => {
        const input = create('select');
        input.append(...options.map(([value, name]) => new Option(name, value)));
        input.addEventListener('change', () => onChange(input.value));

        return addField(label, input, (item) => String(item[field] ?? ''));
    };
    const createCheckbox = (label, field) => {
        const input = create('input');
        input.type = 'checkbox';
        input.addEventListener('change', () => changeItem({ [field]: input.checked }));

        return addField(label, input, (item) => item[field], 'template-field--check');
    };
    const createColor = (label, read, write, key) => {
        const row = create('div', 'template-color');
        const input = create('input');
        input.type = 'color';
        input.addEventListener('input', () => write(input.value, key));
        const swatches = create('div', 'template-color__swatches');
        swatches.append(
            ...COLORS.map((color) => {
                const button = createButton('', '', () => write(color, null), 'template-color__swatch');
                button.style.background = color;
                button.title = color;
                button.setAttribute('aria-label', `${label}: ${color}`);

                return button;
            })
        );
        row.append(addField(label, input, read), swatches);

        return row;
    };
    const createItemColor = (label, field) =>
        createColor(
            label,
            (item) => item[field],
            (value, key) => changeItem({ [field]: value }, key),
            field
        );
    const createButtons = (...buttons) => {
        const row = create('div', 'template-buttons');
        row.append(...buttons);

        return row;
    };
    const createGroup = (title, ...content) => {
        const group = create('section', 'template-group');
        group.append(...(title ? [create('h3', '', title)] : []), ...content);

        return group;
    };
    const FLIPS = ['none', 'horizontal', 'vertical', 'both'].map((flip) => [flip, 'flip_' + flip]);
    const getOptions = (list) => list.map(([value, key]) => [value, text(key)]);

    const createStroke = (label) => {
        const color = createItemColor(text('stroke_color'), 'stroke');
        // Without a line, its color would only take space.
        toggles.push((item) => {
            color.hidden = item.strokeWidth === 0;
        });

        return [createNumber(text(label), 'strokeWidth', 0, 100), color];
    };

    const createTextArea = (label, field, maxLength, rows, onInput) => {
        const input = create(rows === 1 ? 'input' : 'textarea');
        Object.assign(input, { maxLength, autocomplete: 'off' });
        if (rows > 1) {
            input.rows = rows;
        }
        input.addEventListener(rows === 1 ? 'change' : 'input', () => onInput(input.value));

        return addField(label, input, (item) => item[field], 'template-field--wide');
    };

    const uploadFont = async () => {
        const file = await chooseFile('#template-font');
        const answer = file && (await run(() => request('font', { template: file })));
        if (!answer) {
            return;
        }
        ownFonts = answer.fonts;
        updateFonts();
        panelKey = '';
        if (answer.name) {
            await templateDraw.loadFonts([{ type: 'text', font: answer.name }]);
            changeItem({ font: answer.name });
        } else {
            drawPanel();
            toast(text('font_there'));
        }
    };
    const setFont = async (font) => {
        await templateDraw.loadFonts([{ type: 'text', font }]);
        changeItem({ font });
    };
    const replacePicture = async () => {
        const picture = await choosePicture();
        if (picture) {
            const item = getItem();
            // The new picture covers the same place in its own shape.
            const factor = Math.sqrt((item.w * item.h) / (picture.width * picture.height));
            const [w, h] = [picture.width * factor, picture.height * factor];
            changeItem({
                picture: picture.name,
                w,
                h,
                x: item.x + (item.w - w) / 2,
                y: item.y + (item.h - h) / 2
            });
        }
    };

    const GROUPS = {
        photo: () => [
            createGroup(
                '',
                createSelect(
                    text('photo_index'),
                    'index',
                    [1, 2, 3, 4, 5, 6].map((index) => [index, text('photo_number', String(index))]),
                    (value) => {
                        changePhotoNumber(Number(value));
                        drawPanel(true);
                    }
                ),
                create('p', 'strips-hint', text('photo_index_text')),
                createSelect(
                    text('shape'),
                    'shape',
                    getOptions([
                        ['rect', 'shape_rect'],
                        ['ellipse', 'shape_ellipse']
                    ])
                ),
                createSlider(text('radius'), 'radius', 0, 100),
                ...createStroke('frame_width')
            ),
            createGroup(
                text('photo_inside'),
                ...(boxes.photos ? [] : [create('p', 'strips-hint', text('photo_inside_text'))]),
                createSlider(text('photo_zoom'), 'zoom', 1, 4, 0.05),
                createSlider(text('photo_x'), 'panX', -100, 100),
                createSlider(text('photo_y'), 'panY', -100, 100),
                createSelect(text('flip'), 'flip', getOptions(FLIPS)),
                createSelect(text('filter'), 'filter', Object.entries(settings.filters), (value) =>
                    changeItem({ filter: value || null })
                )
            )
        ],
        picture: () => [
            createGroup(
                '',
                createButtons(createButton(text('picture_replace'), 'fa-image', replacePicture)),
                createSlider(text('radius'), 'radius', 0, 100),
                createSelect(text('flip'), 'flip', getOptions(FLIPS)),
                createSlider(text('opacity'), 'opacity', 0, 100)
            )
        ],
        text: () => [
            createGroup(
                '',
                createTextArea(text('text'), 'text', settings.maxText, 3, (value) =>
                    changeItem({ text: value }, 'text')
                ),
                createSelect(
                    text('font'),
                    'font',
                    [
                        ...Object.entries(settings.fonts).map(([key, { name }]) => [key, name]),
                        ...Object.keys(ownFonts).map((name) => [name, name.replace(/\.ttf$/i, '')])
                    ],
                    setFont
                ),
                createButtons(createButton(text('font_upload'), 'fa-upload', uploadFont, 'strips-link')),
                createNumber(text('size'), 'size', 8, 800),
                createItemColor(text('color'), 'color'),
                createSelect(
                    text('align'),
                    'align',
                    getOptions([
                        ['left', 'align_left'],
                        ['center', 'align_center'],
                        ['right', 'align_right']
                    ])
                ),
                createCheckbox(text('bold'), 'bold'),
                createCheckbox(text('italic'), 'italic')
            ),
            createGroup(
                text('more'),
                createSlider(text('spacing'), 'spacing', -20, 100),
                createSlider(text('leading'), 'leading', 60, 300),
                ...createStroke('stroke_width'),
                createSlider(text('opacity'), 'opacity', 0, 100)
            )
        ],
        date: () => [
            createGroup(
                '',
                create('p', 'strips-hint', text('date_text')),
                createSelect(
                    text('date_format'),
                    'format',
                    Object.entries(settings.dates).map(([format, { text: words }]) => [format, words])
                ),
                createSelect(text('font'), 'font', [
                    ['dosis', 'Dosis'],
                    ['script', 'Great Vibes']
                ]),
                createItemColor(text('color'), 'color'),
                createSelect(
                    text('align'),
                    'align',
                    getOptions([
                        ['left', 'align_left'],
                        ['center', 'align_center'],
                        ['right', 'align_right']
                    ])
                )
            )
        ],
        rect: () => [
            createGroup(
                '',
                createItemColor(text('fill'), 'fill'),
                createSlider(text('radius'), 'radius', 0, 100),
                ...createStroke('stroke_width'),
                createSlider(text('opacity'), 'opacity', 0, 100)
            )
        ],
        ellipse: () => [
            createGroup(
                '',
                createItemColor(text('fill'), 'fill'),
                ...createStroke('stroke_width'),
                createSlider(text('opacity'), 'opacity', 0, 100)
            )
        ],
        qr: () => [
            createGroup(
                '',
                createTextArea(text('link'), 'link', settings.maxLink, 1, async (value) => {
                    const link = value.trim();
                    const id = editor.selected;
                    await run(() => loadCode(link));
                    if (getItem()?.id === id) {
                        changeItem({ link });
                    }
                }),
                create('p', 'strips-hint', text('link_text')),
                createItemColor(text('color'), 'color'),
                createItemColor(text('back'), 'back')
            )
        ]
    };

    const createPlace = (item) => {
        const buttons = [
            ['left', 'fa-align-left'],
            ['center', 'fa-align-center'],
            ['right', 'fa-align-right'],
            ['top', 'fa-arrows-up-to-line'],
            ['middle', 'fa-grip-lines'],
            ['bottom', 'fa-arrows-down-to-line']
        ].map(([side, icon]) =>
            createTool(text('place_' + side), icon, () =>
                changeItem(
                    items.align(
                        getItem(),
                        side,
                        editor.sheetMode,
                        side === 'center' || side === 'middle' ? 0 : SAFE_ZONE
                    )
                )
            )
        );
        const numbers = create('div', 'template-numbers');
        numbers.append(createNumber('X', 'x', -5400, 5400), createNumber('Y', 'y', -5400, 5400));
        if (item.type !== 'text') {
            const keep = (field, other) => (value) =>
                items.keepsRatio(item)
                    ? { [field]: value, [other]: (getItem()[other] * value) / getItem()[field] }
                    : { [field]: value };
            numbers.append(
                createNumber(text('width'), 'w', 4, 5400, { write: keep('w', 'h') }),
                createNumber(text('height'), 'h', 4, 5400, { write: keep('h', 'w') })
            );
        }
        if (items.canTurn(item)) {
            numbers.append(createNumber(text('rotation'), 'rotation', -180, 180));
        }

        return createGroup(text('place'), createButtons(...buttons), numbers);
    };

    const reorder = (way) => setItems(items.reorder(editor.state.items, editor.selected, way));
    const duplicate = () => {
        const item = getItem();
        if (item && items.canAdd(editor.state.items, item.type, editor.sheetMode)) {
            const { items: list, id } = items.duplicate(editor.state.items, item.id, editor.sheetMode);
            editor.selected = id;
            setItems(list);
        }
    };
    const remove = () => {
        const item = getItem();
        if (item && !item.locked) {
            editor.selected = null;
            setItems(items.remove(editor.state.items, item.id));
        }
    };

    const createItemPanel = (item) => [
        create('h2', '', getLabel(item)),
        createButtons(
            createTool(text('duplicate'), 'fa-clone', duplicate),
            createTool(text('delete'), 'fa-trash', remove)
        ),
        ...GROUPS[item.type](),
        createPlace(item)
    ];

    const createDesignPanel = () => {
        const enabled = create('input');
        enabled.type = 'checkbox';
        enabled.addEventListener('change', () => {
            editor.enabled = enabled.checked;
            refresh();
        });
        const photos = create('input');
        photos.type = 'checkbox';
        photos.addEventListener('change', () => setBoxes({ photos: photos.checked }));
        const content = [
            create('h2', '', text('design')),
            create('p', '', text('design_text')),
            createGroup(
                text('background'),
                createColor(
                    text('color'),
                    () => editor.state.background,
                    (background, key) => commit({ background }, key),
                    'background'
                ),
                create('p', 'strips-hint', text('background_text'))
            ),
            createGroup(
                text('boxes'),
                createColor(
                    text('color'),
                    () => boxes.color,
                    (color) => setBoxes({ color, photos: false })
                ),
                addField(text('photos'), photos, () => boxes.photos, 'template-field--check'),
                create('p', 'strips-hint', text('boxes_text'))
            )
        ];
        if (editor.sheetMode === items.SHEET) {
            content.push(
                createGroup(
                    text('strips'),
                    create('p', 'strips-hint', text('copy_right_text')),
                    createButtons(
                        createButton(text('copy_right'), 'fa-clone', () =>
                            setItems(items.copyToRight(editor.state.items))
                        )
                    )
                )
            );
        }
        if (items.isFull(editor.sheetMode)) {
            content.push(createGroup(text('paper'), create('p', 'strips-hint', text('paper_text'))));
        }
        content.push(
            createGroup(
                text('guests'),
                addField(text('enabled'), enabled, () => editor.enabled, 'template-field--check'),
                create('p', 'strips-hint', text('enabled_text'))
            )
        );

        return content;
    };

    /** The fields stay while the same item is open, so typing is not interrupted. */
    const drawPanel = (isForced = false) => {
        const item = getItem();
        const key = item ? item.id + item.type : 'design' + editor.sheetMode;
        if (key !== panelKey) {
            fields = [];
            toggles = [];
            panel.replaceChildren(...(item ? createItemPanel(item) : createDesignPanel()));
            panel.scrollTop = 0;
            panelKey = key;
        }
        if (item) {
            panel.firstElementChild.textContent = getLabel(item);
        }
        toggles.forEach((toggle) => toggle(item));
        fields.forEach(({ input, read }) => {
            const value = read(item);
            if (input.type === 'checkbox') {
                input.checked = value;
            } else if (isForced || document.activeElement !== input || input.type === 'range') {
                if (input.value !== value) {
                    input.value = value;
                }
            }
        });
    };

    const showBoxes = () => {
        find('[data-action="photos"]').setAttribute('aria-pressed', String(boxes.photos));
        draw();
    };
    const setBoxes = (changes) => {
        Object.assign(boxes, changes);
        photoBoxes.save(boxes);
        showBoxes();
        drawPanel();
    };
    showBoxes();

    // ---------------------------------------------------------------- new items

    const uploadPicture = async (file) => {
        const answer = await run(async () => {
            const { picture } = await request('art', { template: file });
            urls[picture.name] = picture.url;
            await loadPicture(picture.name);

            return picture;
        });

        return answer ?? null;
    };
    const choosePicture = async () => {
        const file = await chooseFile('#template-picture');

        return file && uploadPicture(file);
    };
    const addItem = (type, values = {}) => {
        const list = items.add(editor.state.items, type, values, editor.sheetMode);
        const item = list.at(-1);
        editor.selected = item.id;
        setItems(list);
    };
    const addPicture = (picture, share = 0.8) => {
        if (picture) {
            const { height } = items.CANVAS[editor.sheetMode];
            const factor = Math.min(
                (items.getPart(editor.sheetMode) * share) / picture.width,
                (height * share) / picture.height
            );
            addItem('picture', { picture: picture.name, w: picture.width * factor, h: picture.height * factor });
        }
    };
    const addText = async () => {
        await templateDraw.loadFonts([{ type: 'text', font: items.TYPES.text.font }]);
        const { height } = items.CANVAS[editor.sheetMode];
        const values = templateDraw.fitText({
            ...items.TYPES.text,
            type: 'text',
            rotation: 0,
            text: text('text_new'),
            x: items.getPart(editor.sheetMode) / 2 - 150,
            // Below the photos of createPhotos()
            y: height - (items.isFull(editor.sheetMode) ? 190 : 240)
        });
        addItem('text', values);
        panel.querySelector('textarea')?.select();
    };
    const addLogo = async () => {
        const choices = create('div', 'template-logos');
        let chosen = 0;
        const buttons = settings.logos.map((url, position) => {
            const button = createButton(
                '',
                '',
                () => {
                    chosen = position;
                    closeDialog('logo');
                },
                'template-logos__choice'
            );
            const image = create('img');
            image.src = url;
            image.alt = text('logo_number', String(position + 1));
            button.append(image);

            return button;
        });
        choices.append(...buttons);
        const answer = await ask({
            title: text('logo_title'),
            content: [choices],
            buttons: [['', text('cancel'), false]]
        });
        if (answer !== 'logo') {
            return;
        }
        const file = await fetch(settings.logos[chosen]).then((response) => (response.ok ? response.blob() : null));
        if (file) {
            addPicture(await uploadPicture(file), 0.45);
        }
    };
    const adders = {
        picture: async () => addPicture(await choosePicture()),
        logo: addLogo,
        text: addText
    };

    // ---------------------------------------------------------------- touch, mouse, keyboard

    const getPoint = ({ clientX, clientY }) => {
        const { left, top } = stage.getBoundingClientRect();

        return { x: (clientX - left) / scale, y: (clientY - top) / scale };
    };
    let drag = null;

    view.addEventListener('pointerdown', (event) => {
        if (!editor || isBusy || event.button !== 0) {
            return;
        }
        // A field that is open keeps its value.
        document.activeElement?.blur?.();
        const point = getPoint(event);
        const { handle } = event.target.dataset;
        let item = getItem();
        if (!handle) {
            // A selected item can be dragged also below another one.
            const isInside = item && !item.hidden && !item.locked && items.contains(item, point.x, point.y);
            const hit = items.find(editor.state.items, point.x, point.y, 8);
            if (!isInside) {
                item = hit;
                select(hit?.id ?? null);
            }
            if (!item) {
                return;
            }
            drag = { hit: isInside ? hit : null };
        } else {
            drag = {};
        }
        Object.assign(drag, { handle, item, point, pointer: event.pointerId, isMoved: false });
        view.setPointerCapture(event.pointerId);
        event.preventDefault();
    });

    view.addEventListener('pointermove', (event) => {
        if (!drag || drag.pointer !== event.pointerId) {
            return;
        }
        const point = getPoint(event);
        const [dx, dy] = [point.x - drag.point.x, point.y - drag.point.y];
        // A finger is never quite still.
        if (!drag.isMoved && Math.hypot(dx, dy) * scale < 4) {
            return;
        }
        drag.isMoved = true;
        const { sheetMode } = editor;
        let next;
        let lines;
        if (drag.handle === 'turn') {
            next = items.rotate(drag.item, point.x, point.y, { sheetMode, snap: !event.altKey });
        } else if (drag.handle) {
            const keepRatio = items.keepsRatio(drag.item) || event.shiftKey;
            next = templateDraw.fitText(items.resize(drag.item, drag.handle, dx, dy, { sheetMode, keepRatio }));
        } else {
            ({ item: next, lines } = items.move(drag.item, dx, dy, {
                sheetMode,
                others: editor.state.items.filter(({ id }) => id !== drag.item.id),
                threshold: isSnapOn && !event.altKey ? 7 / scale : 0
            }));
        }
        editor.state = {
            ...editor.state,
            items: editor.state.items.map((item) => (item.id === next.id ? next : item))
        };
        drawLines(lines);
        drawSelection();
        draw();
    });

    const endDrag = (event) => {
        if (!drag || drag.pointer !== event.pointerId) {
            return;
        }
        const { isMoved, hit, item } = drag;
        drag = null;
        drawLines();
        if (isMoved) {
            commit({});
        } else if (hit && hit.id !== item.id) {
            // A second tap on the same place takes the item in front.
            select(hit.id);
        }
    };
    view.addEventListener('pointerup', endDrag);
    view.addEventListener('pointercancel', endDrag);
    view.addEventListener('dblclick', () => {
        if (getItem()?.type === 'text') {
            panel.querySelector('textarea').select();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (!editor || isBusy || dialog.open) {
            return;
        }
        const key = event.key.toLowerCase();
        const isTyping = /^(?:INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName);
        if (event.ctrlKey || event.metaKey) {
            if (key === 's') {
                event.preventDefault();
                document.activeElement?.blur?.();
                save();
            } else if (!isTyping && (key === 'z' || key === 'y')) {
                event.preventDefault();
                const direction = key === 'y' || event.shiftKey ? 'redo' : 'undo';
                if (editor.history[direction === 'redo' ? 'canRedo' : 'canUndo']()) {
                    travel(direction);
                }
            } else if (!isTyping && key === 'd') {
                event.preventDefault();
                duplicate();
            }

            return;
        }
        const item = getItem();
        if (isTyping || !item || event.altKey) {
            return;
        }
        const ways = { arrowleft: [-1, 0], arrowright: [1, 0], arrowup: [0, -1], arrowdown: [0, 1] };
        if (ways[key] && !item.locked) {
            event.preventDefault();
            const step = event.shiftKey ? 10 : 1;
            changeItem({ x: item.x + ways[key][0] * step, y: item.y + ways[key][1] * step }, 'keys');
        } else if (key === 'delete' || key === 'backspace') {
            event.preventDefault();
            remove();
        } else if (key === 'escape') {
            select(null);
        }
    });

    // ---------------------------------------------------------------- save and preview

    const createTemplate = () =>
        new Promise((resolve, reject) => {
            templateDraw
                .drawTemplate(editor.state, items.CANVAS[editor.sheetMode], assets)
                .toBlob(
                    (blob) => (blob ? resolve(blob) : reject(new RequestError('server', 'No picture'))),
                    'image/png'
                );
        });

    /** Problems that stop saving and the preview */
    const checkDesign = async () => {
        const { slots } = items.toDesign(editor.state.items, editor.sheetMode);
        let problem = null;
        if (slots.length === 0) {
            problem = 'hint_no_photo';
        } else if (items.hasDateTwice(editor.state.items, editor.sheetMode)) {
            problem = 'hint_date_twice';
        }
        if (problem) {
            await ask({ title: text('error_title'), content: text(problem) });
        }

        return problem === null;
    };

    /** The content of strip.json. The template is drawn and sent to the booth first. */
    const createData = async (isWithItems) => {
        await loadAssets(editor.state.items);
        const { picture } = await request('import', {
            template: await createTemplate(),
            ...(items.isFull(editor.sheetMode) ? { sheet: 'full' } : {})
        });
        const { shotCount, slots, dates } = items.toDesign(editor.state.items, editor.sheetMode);
        const { group, season, cutGuide, printCalibration } = editor.data;

        return {
            schemaVersion: isWithItems ? 4 : 3,
            ...(editor.id ? { id: editor.id } : {}),
            name: editor.name.trim() || text('new_name'),
            enabled: editor.enabled,
            ...(group ? { group } : {}),
            ...(season ? { season } : {}),
            shotCount,
            sheetMode: items.isFull(editor.sheetMode) ? items.FULL : editor.sheetMode,
            renderLayer: 'overlay',
            canvas: items.CANVAS[editor.sheetMode],
            templateImage: picture.name,
            slots,
            ...(dates.length ? { dates } : {}),
            ...(cutGuide ? { cutGuide } : {}),
            ...(printCalibration ? { printCalibration } : {}),
            ...(isWithItems ? { artwork: { background: editor.state.background, items: editor.state.items } } : {})
        };
    };

    const save = async () => {
        if (editor.name.trim() === '') {
            await ask({ title: text('name_title'), content: text('name_text') });
            find('#template-name').focus();

            return false;
        }
        if (!(await checkDesign())) {
            return false;
        }
        const content = getContent();
        const answer = await run(async () => request('save', { data: await createData(true), token: editor.token }));
        if (!answer) {
            return false;
        }
        const { id, token, data, enabled } = answer.design;
        Object.assign(editor, { id, token, data, saved: content });
        history.replaceState(null, '', '?id=' + encodeURIComponent(id));
        writeDraft(null);
        refresh();
        toast(text(enabled ? 'saved_on' : 'saved_off'), 'isSuccess', 6000);

        return true;
    };

    const print = async (data) => {
        const blob = await request('preview', { data, sheet: '1' }, true);
        const url = URL.createObjectURL(blob);
        await photoboothTools.printSheet({ url, copies: 1 });
        setTimeout(() => URL.revokeObjectURL(url), 60000);
        const { counted } = await request('printed').catch(() => ({ counted: false }));
        if (!counted) {
            toast(text('test_print_lost'), 'isError', 8000);
        }
    };

    const preview = async () => {
        if (!(await checkDesign())) {
            return;
        }
        const result = await run(async () => {
            const data = await createData(false);

            return { data, url: URL.createObjectURL(await request('preview', { data }, true)) };
        });
        if (!result) {
            return;
        }
        const image = create('img', 'template-preview');
        image.src = result.url;
        image.alt = text('preview');
        const answer = await ask({
            title: text('preview'),
            content: [image, create('p', 'strips-hint', text('preview_text'))],
            buttons: [
                ['print', text('test_print'), false],
                ['', text('close'), true]
            ]
        });
        URL.revokeObjectURL(result.url);
        if (answer === 'print') {
            await run(() => print(result.data));
        }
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
        editor = null;
        location.assign(settings.listUrl);
    };

    // ---------------------------------------------------------------- start

    const showPage = (name) =>
        all('[data-page]').forEach((page) => {
            page.hidden = page.dataset.page !== name;
        });

    const openEditor = async ({
        id = null,
        token = null,
        name = '',
        enabled = false,
        sheetMode,
        state,
        saved,
        data = {}
    }) => {
        await run(() => loadAssets(state.items));
        editor = { id, token, name, enabled, sheetMode, state, data, selected: null };
        editor.history = stripsMath.createHistory(state);
        editor.saved = saved ?? getContent();
        panelKey = '';
        zoom = 1;
        find('#template-name').value = name;
        showPage('editor');
        resizeView();
        refresh();
    };

    const openDesign = async (id) => {
        const answer = await run(() => request('get', { id }));
        const { design } = answer ?? {};
        if (!design?.data?.artwork) {
            location.assign(settings.listUrl);

            return;
        }
        Object.assign(urls, design.artworkUrls);
        const { artwork, name } = design.data;
        await openEditor({
            id: design.id,
            token: design.token,
            name,
            enabled: design.enabled,
            sheetMode: items.getMode(design.data),
            state: artwork,
            data: design.data
        });
    };

    /** Only designs with items can be opened here. The others are on Strip Designs. */
    const showOwn = async () => {
        const { designs } = await request('list').catch(() => ({ designs: [] }));
        const own = designs.filter(({ data }) => data?.artwork);
        find('#template-own').hidden = own.length === 0;
        find('.template-own').replaceChildren(
            ...own.map(({ id, name, enabled, templateUrl }) => {
                const link = create('a');
                link.href = '?id=' + encodeURIComponent(id);
                const image = create('img');
                Object.assign(image, { src: templateUrl ?? '', alt: '', loading: 'lazy' });
                link.append(
                    image,
                    create('strong', '', name),
                    create('span', '', text(enabled ? 'own_on' : 'own_off'))
                );

                return link;
            })
        );
    };

    const showStart = () => {
        showOwn();
        const draft = readDraft();
        find('#template-draft').hidden = !draft;
        if (draft) {
            find('#template-draft p').textContent = text('draft', draft.name || text('new_name'));
        }
        showPage('start');
    };

    const actions = {
        'continue-draft': () => {
            const draft = readDraft();
            Object.assign(urls, draft.urls);
            openEditor(draft);
        },
        'discard-draft': () => {
            writeDraft(null);
            showStart();
        },
        undo: () => travel('undo'),
        redo: () => travel('redo'),
        front: () => reorder('front'),
        forward: () => reorder('forward'),
        backward: () => reorder('backward'),
        back_layer: () => reorder('back'),
        'zoom-in': () => {
            zoom = Math.min(4, zoom * 1.25);
            resizeView();
        },
        'zoom-out': () => {
            zoom = Math.max(1, zoom / 1.25);
            resizeView();
        },
        snap: ({ currentTarget }) => {
            isSnapOn = !isSnapOn;
            currentTarget.setAttribute('aria-pressed', String(isSnapOn));
        },
        guides: ({ currentTarget }) => {
            areGuidesOn = !areGuidesOn;
            currentTarget.setAttribute('aria-pressed', String(areGuidesOn));
            drawGuides();
        },
        photos: () => setBoxes({ photos: !boxes.photos }),
        save,
        preview,
        close
    };
    all('[data-action]').forEach((button) =>
        button.addEventListener('click', (event) => {
            if (!isBusy) {
                actions[button.dataset.action](event);
            }
        })
    );
    all('[data-add]').forEach((button) =>
        button.addEventListener('click', () => {
            if (!isBusy) {
                (adders[button.dataset.add] ?? addItem)(button.dataset.add);
            }
        })
    );
    all('[data-start]').forEach((button) => {
        const { start: sheetMode, photos } = button.dataset;
        const list = items.createPhotos(Number(photos), sheetMode);
        const { width, height } = items.CANVAS[sheetMode];
        button.querySelector('.template-start__picture').append(
            ...list.map(({ x, y, w, h }) => {
                const box = create('span');
                Object.assign(box.style, {
                    left: (x / width) * 100 + '%',
                    top: (y / height) * 100 + '%',
                    width: (w / width) * 100 + '%',
                    height: (h / height) * 100 + '%'
                });

                return box;
            })
        );
        button.addEventListener('click', () => {
            const state = { background: '#efe8d3', items: items.createPhotos(Number(photos), sheetMode) };
            openEditor({ sheetMode, state });
        });
    });
    find('#template-name').addEventListener('input', ({ target }) => {
        editor.name = target.value;
        refresh();
    });
    window.addEventListener('beforeunload', (event) => {
        if (isDirty()) {
            event.preventDefault();
        }
    });
    new ResizeObserver(resizeView).observe(view);

    updateFonts();
    const start = async () => {
        await Promise.all([
            document.fonts.load('100px "Strip Dosis"'),
            document.fonts.load('100px "Strip Script"')
        ]).catch(() => undefined);
        samples.push(...(await Promise.all(settings.samples.map(openImage))).filter(Boolean));
        const id = new URLSearchParams(location.search).get('id');
        if (id) {
            await openDesign(id);
        } else {
            showStart();
        }
        root.classList.add('is-ready');
    };
    start();
});
