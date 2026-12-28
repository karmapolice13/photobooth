/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The Booth Screens page (admin/screens). Staff choose the look of the guest screens and turn animations on or off. api/screens.php saves it and
 * says which look is shown today.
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
            settings.texts['screens:' + key] ?? key
        );
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    const createButton = (label, look, onClick) => {
        const button = create('button', 'qr-button' + look, label);
        button.type = 'button';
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
    const showSwitch = (element, isOn) => {
        element.disabled = false;
        element.setAttribute('aria-checked', String(isOn));
        element.querySelector('.qr-switch__value').textContent = text(isOn ? 'on' : 'off');
    };
    const dialog = byId('dialog');
    const cards = [...root.querySelectorAll('[data-look]')].map((card) => ({
        card,
        look: card.dataset.look,
        group: card.closest('[data-group]').dataset.group,
        button: card.querySelector('.screens-card__choose'),
        marks: card.querySelector('.screens-card__marks')
    }));
    let state = null;

    class RequestError extends Error {
        constructor(reason, message = '') {
            super(message);
            this.reason = reason;
        }
    }

    const request = async (fields = null, isRepeated = false) => {
        let response;
        try {
            response = await fetch(API, {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(30000)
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
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status);
    };

    const openDialog = (title, content, buttons) => {
        const heading = create('h2', '', title);
        heading.id = 'screens-dialog-title';
        const bar = create('div', 'qr-dialog__buttons');
        bar.append(
            createButton(text('close'), ' qr-button--plain', () => dialog.close()),
            ...buttons
        );
        dialog.replaceChildren(heading, ...content, bar);
        if (!dialog.open) {
            dialog.showModal();
        }
        bar.lastElementChild.focus();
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
        const known = ['offline', 'changed'].includes(reason) ? reason : 'server';
        openDialog(text('error_title'), [create('p', '', text('error_' + known))], []);
    };

    // The normal screens cannot be chosen while the date decides, because they are always used between the seasons.
    const canChoose = ({ look }) => state !== null && !(state.season === 'auto' && look === NORMAL);
    const isChosen = ({ look, group }) => (state.season === 'auto' ? state.looks[group] : state.season) === look;
    const getMarks = (item) => {
        const isToday = state.today === item.look;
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

    const show = () => {
        const isAuto = state.season === 'auto';
        byId('today').textContent = text('now_title', text('name_' + state.today));
        byId('mode').textContent = text(isAuto ? 'by_date_on' : 'by_date_off');
        byId('camera').hidden = !state.isCameraBehind || state.season === NORMAL;
        showSwitch(byDate, isAuto);
        showSwitch(animations, state.animations);
        root.classList.toggle('screens--by-date', isAuto);
        root.querySelectorAll('[data-dates]').forEach((element) => {
            const dates = state.dates[element.dataset.dates] ?? [];
            element.hidden = !isAuto;
            element.textContent =
                dates.map(({ from, to }) => text('dates', formatDay(from), formatDay(to))).join(', ') ||
                text('no_dates');
        });
        cards.forEach((item) => {
            item.button.disabled = !canChoose(item);
            item.button.setAttribute('aria-pressed', String(canChoose(item) && isChosen(item)));
            item.marks.replaceChildren(
                ...getMarks(item).map(([icon, key]) => {
                    const mark = create('span', 'screens-card__mark');
                    const symbol = create('i', 'fa fa-' + icon);
                    symbol.setAttribute('aria-hidden', 'true');
                    mark.append(symbol, ' ' + text('mark_' + key));

                    return mark;
                })
            );
        });
    };

    const save = async (fields, message) => {
        if (root.classList.contains('is-busy')) {
            return;
        }
        root.classList.add('is-busy');
        try {
            state = await request(fields);
            show();
            openToast(message, 'isSuccess', 5000);
        } catch (error) {
            if (error.reason === 'changed') {
                await load();
            }
            showError(error);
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

        return save(
            { name: isAuto ? 'season_' + group : 'season', value: look },
            isAuto ? text('saved_season', text('name_' + look), text(group)) : text('saved')
        );
    };

    cards.forEach((item) => {
        item.button.addEventListener('click', () => !isChosen(item) && choose(item));
        item.card.querySelector('.screens-card__large').addEventListener('click', () => {
            const picture = item.card.querySelector('img').cloneNode();
            picture.alt = text('name_' + item.look);
            const label = state?.season === 'auto' ? text('use_for', text(item.group)) : text('use');
            const use = createButton(label, '', () => {
                dialog.close();
                choose(item);
            });
            openDialog(text('name_' + item.look), [picture], canChoose(item) && !isChosen(item) ? [use] : []);
        });
    });

    byDate.addEventListener('click', () =>
        save({ name: 'season', value: state.season === 'auto' ? NORMAL : 'auto' }, text('saved'))
    );

    animations.addEventListener('click', () =>
        save({ name: 'animations', value: state.animations ? 'off' : 'on' }, text('saved'))
    );

    load();
});
