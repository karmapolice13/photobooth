/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The page Print Alignment (admin/print). api/printAlignment.php works out the correction and draws the sheets.
 * Nothing is saved before the owner has seen it and taps Save.
 */
$(function () {
    const root = document.getElementById('alignment');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/printAlignment.php';
    // Size of the sheet, 300 pixels for an inch
    const SHEET = { width: 1200, height: 1800 };
    const PIXELS = 300 / 25.4;
    const NUMBERS = ['offsetX', 'offsetY', 'bleedScale'];
    const EDGES = ['left', 'right', 'top', 'bottom'];

    const byId = (id) => document.getElementById('alignment-' + id);
    const all = (selector) => [...root.querySelectorAll(selector)];
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['print_alignment:' + key] ?? key
        );
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };

    const dialog = byId('dialog');
    const form = byId('form');
    // "values", "defaults", and "limits" of the server
    let saved = null;
    let values = null;
    // Millimeters from the test sheet, once they were used
    let reading = null;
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
            response = await fetch(API, {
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
            return request(fields, true);
        }
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status);
    };
    const toFields = (current) => ({ ...current, edgeFill: current.edgeFill ? '1' : '0' });
    const getSheetUrl = (current = null) =>
        API + '?' + new URLSearchParams({ action: 'sheet', ...(current ? toFields(current) : {}) });

    // ---------------------------------------------------------------- questions and errors

    const ask = (title, content, buttons) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'alignment-dialog-title';
            const bar = create('div', 'qr-dialog__buttons');
            bar.append(
                ...buttons.map(([value, label, look]) => {
                    const button = create('button', 'qr-button' + (look ? ' qr-button--' + look : ''), label);
                    button.type = 'button';
                    button.dataset.answer = value;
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
            bar.lastElementChild.focus();
        });

    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Print alignment: ' + reason, error.message);
        if (['login', 'csrf'].includes(reason)) {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await ask(text('login_title'), [text('login_text'), link], [['', text('close'), 'plain']]);

            return;
        }
        const known = ['offline', 'changed', 'invalid', 'too_far', 'white_border', 'print'].includes(reason)
            ? reason
            : 'server';
        await ask(text('error_title'), [text('error_' + known)], [['', text('close'), 'plain']]);
    };

    /** Runs a job that waits for the server, one at a time. */
    const run = async (button, job) => {
        if (isBusy || !saved) {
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

    // ---------------------------------------------------------------- view

    const isSame = (a, b) => Object.keys(b).every((field) => a[field] === b[field]);
    const isMoved = (current) => NUMBERS.some((field) => current[field] !== saved.defaults[field]);
    const isDirty = () => saved !== null && !isSame(values, saved.values);
    const formatNumber = (value) => value.toLocaleString([], { maximumFractionDigits: 1 });
    const describeOffset = (field, value) => {
        if (value === 0) {
            return text('not_moved');
        }
        const [less, more] = { offsetX: ['left', 'right'], offsetY: ['up', 'down'] }[field];

        return text('moved_' + (value < 0 ? less : more), formatNumber(Math.abs(value) / PIXELS));
    };
    const describe = (current) => {
        const parts = ['offsetX', 'offsetY']
            .filter((field) => current[field] !== 0)
            .map((field) => describeOffset(field, current[field]));
        if (current.bleedScale !== 100) {
            parts.push(text('scaled', formatNumber(current.bleedScale)));
        }

        return parts.join(', ');
    };

    /** The part of the sheet that this printer cuts off, once it is known from the test sheet */
    const drawLost = (sheet) => {
        EDGES.forEach((edge) => {
            const side = edge === 'left' || edge === 'right' ? SHEET.width : SHEET.height;
            const size = reading ? (100 * reading[edge] * PIXELS) / side : 0;
            const area = sheet.querySelector(`[data-lost="${edge}"]`);
            area.style[side === SHEET.width ? 'width' : 'height'] = size + '%';
        });
        const cut = 50 + (100 * (reading?.cut ?? 0) * PIXELS) / SHEET.width;
        sheet.querySelector('.alignment__cut').style.left = cut + '%';
    };
    let timer;
    const drawPictures = () => {
        [byId('before'), byId('after')].forEach(drawLost);
        byId('legend').hidden = !reading;
        clearTimeout(timer);
        // Each picture takes the server a moment.
        timer = setTimeout(() => {
            const picture = byId('after').querySelector('img');
            const url = getSheetUrl(values);
            if (picture.getAttribute('src') !== url) {
                picture.src = url;
            }
        }, 250);
    };

    const drawState = () => {
        const corrected = isMoved(saved.values);
        byId('status').dataset.state = corrected ? 'on' : 'off';
        byId('status').querySelector('.qr-status__icon i').className = 'fa ' + (corrected ? 'fa-check' : 'fa-minus');
        byId('status-title').textContent = text(corrected ? 'state_on' : 'state_off');
        byId('status-text').textContent = corrected ? describe(saved.values) + '.' : text('state_off_text');
        byId('reset').hidden = isSame(saved.values, saved.defaults);
    };

    const draw = () => {
        const dirty = isDirty();
        NUMBERS.forEach((field) => {
            const input = byId(field);
            if (document.activeElement !== input) {
                input.value = values[field];
            }
            if (field !== 'bleedScale') {
                byId(field + '-text').textContent = describeOffset(field, values[field]);
            }
        });
        byId('edgeFill').setAttribute('aria-checked', String(values.edgeFill));
        byId('pageSize').value = values.pageSize;
        byId('save').disabled = !dirty;
        byId('save').classList.toggle('isDirty', dirty);
        byId('discard').disabled = !dirty;
        let result = 'result_saved';
        if (dirty) {
            result = isMoved(values) ? 'result_new' : 'result_plain';
        } else if (!isMoved(values)) {
            result = 'result_none';
        }
        byId('result-text').textContent = text(result, describe(values));
        drawPictures();
    };

    const show = (answer) => {
        saved = answer;
        values = { ...answer.values };
        markValues('');
        drawState();
        draw();
    };

    // ---------------------------------------------------------------- numbers from the test sheet

    const markForm = (reason, inputs = []) => {
        all('[data-edge]').forEach((input) => input.toggleAttribute('aria-invalid', false));
        inputs.forEach((input) => input.setAttribute('aria-invalid', 'true'));
        byId('form-error').hidden = !reason;
        byId('form-error').textContent = reason ? text('error_' + reason) : '';
        inputs[0]?.focus();
    };
    const hasWhiteBorder = () => root.querySelector('[name="alignment-border"]:checked').value === '1';
    const drawBorder = () => {
        byId('driver').hidden = !hasWhiteBorder();
        form.hidden = hasWhiteBorder();
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const inputs = all('[data-edge]');
        const wrong = inputs.filter(
            (input) =>
                input.value.trim() === '' || !(Number(input.value) >= 0 && Number(input.value) <= Number(input.max))
        );
        if (wrong.length) {
            markForm('invalid', wrong);

            return;
        }
        markForm('');
        run(form.querySelector('[type="submit"]'), async () => {
            const fields = Object.fromEntries(inputs.map((input) => [input.dataset.edge, Number(input.value)]));
            const cut = byId('cut').value;
            let answer;
            try {
                answer = await request({ action: 'measure', ...fields, cut });
            } catch (error) {
                if (!['invalid', 'too_far'].includes(error.reason)) {
                    throw error;
                }
                markForm(error.reason);

                return;
            }
            // Without a cut, the middle of the paper is taken for it.
            reading = { ...fields, cut: cut === '' ? (fields.left - fields.right) / 2 : Number(cut) };
            values = { ...values, ...answer.values };
            markValues('');
            draw();
            byId('result-title').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        });
    });
    all('[name="alignment-border"]').forEach((input) => input.addEventListener('change', drawBorder));

    // ---------------------------------------------------------------- direct values

    const markValues = (reason, input = null) => {
        NUMBERS.forEach((field) => byId(field).toggleAttribute('aria-invalid', false));
        input?.setAttribute('aria-invalid', 'true');
        byId('values-error').hidden = !reason;
        byId('values-error').textContent = input ? text(reason, input.min, input.max) : '';
    };
    NUMBERS.forEach((field) => {
        const input = byId(field);
        const read = () => {
            const value = Number(input.value);
            const isWhole = field === 'bleedScale' || Number.isInteger(value);

            return input.value.trim() !== '' && isWhole && value >= Number(input.min) && value <= Number(input.max)
                ? Math.round(value * 10) / 10
                : null;
        };
        input.addEventListener('input', () => {
            const value = read();
            if (value !== null && saved) {
                markValues('');
                values = { ...values, [field]: value };
                draw();
            }
        });
        input.addEventListener('change', () => {
            if (saved && read() === null) {
                markValues('error_range', input);
            }
        });
    });
    /** A wrong number is not in the values, so it must not look saved. */
    const hasWrongNumber = () => {
        const wrong = NUMBERS.map(byId).find((input) => input.getAttribute('aria-invalid') === 'true');
        wrong?.focus();

        return wrong !== undefined;
    };
    byId('edgeFill').addEventListener('click', () => {
        if (saved) {
            values = { ...values, edgeFill: !values.edgeFill };
            draw();
        }
    });
    byId('pageSize').addEventListener('change', ({ target }) => {
        if (saved) {
            values = { ...values, pageSize: target.value };
            draw();
        }
    });

    // ---------------------------------------------------------------- save

    const save = async (fields) => {
        const before = saved.values;
        show(await request(fields));
        openToast(text(before.pageSize === saved.values.pageSize ? 'saved' : 'saved_reload'), 'isSuccess', 6000);
    };
    byId('save').addEventListener('click', ({ currentTarget }) => {
        if (!hasWrongNumber()) {
            run(currentTarget, () => save({ action: 'save', ...toFields(values) }));
        }
    });
    byId('discard').addEventListener('click', () => {
        document.activeElement.blur();
        reading = null;
        show(saved);
    });
    byId('reset').addEventListener('click', ({ currentTarget }) =>
        run(currentTarget, async () => {
            const answer = await ask(
                text('reset_title'),
                [text('reset_text')],
                [
                    ['', text('cancel'), 'plain'],
                    ['reset', text('reset'), '']
                ]
            );
            if (answer === 'reset') {
                reading = null;
                await save({ action: 'reset' });
            }
        })
    );

    // ---------------------------------------------------------------- print

    /** @param {object|null} current Values for the sheet, or null for the one that is measured */
    const print = async (current) => {
        const answer = await ask(
            text(current ? 'check' : 'print'),
            [text(current ? 'check_text' : 'print_text'), text('print_counts')],
            [
                ['', text('cancel'), 'plain'],
                ['print', text('print_yes'), '']
            ]
        );
        if (answer !== 'print') {
            return;
        }
        try {
            await photoboothTools.printSheet({ url: getSheetUrl(current), copies: 1, pageSize: values.pageSize });
        } catch (error) {
            throw new RequestError('print', String(error));
        }
        // Only once, because a second try could count the sheet twice or even print again.
        const { counted } = await request({ action: 'printed' }).catch(() => ({ counted: false }));
        if (!counted) {
            openToast(text('print_lost'), 'isError', 8000);
        }
    };
    byId('print').addEventListener('click', ({ currentTarget }) => run(currentTarget, () => print(null)));
    byId('check').addEventListener('click', ({ currentTarget }) => {
        if (!hasWrongNumber()) {
            run(currentTarget, () => print(values));
        }
    });

    window.addEventListener('beforeunload', (event) => {
        if (isDirty()) {
            event.preventDefault();
        }
    });

    // ---------------------------------------------------------------- start

    drawBorder();
    byId('before').querySelector('img').src = getSheetUrl();
    (async () => {
        try {
            show(await request());
        } catch (error) {
            byId('status-title').textContent = text('error_title');
            await showError(error);
        }
    })();
});
