/* exported createStartMenu */
/*
 * The section "Start page" of the Booth Screens page (admin/screens). Staff turn the buttons, the lock, and the camera
 * picture of the start page on or off, and a small picture shows the result. StartPageUtility has the rules, and
 * api/screens.php checks and saves every switch.
 */
/**
 * @param {object} page What the page shares: element, settings, text(), create(), createIcon(), createView(),
 *     showSwitch(), and save()
 * @returns {{show: Function}} show() draws the state of api/screens.php
 */
// eslint-disable-next-line no-unused-vars
function createStartMenu(page) {
    const { element, settings, text, create, createIcon, createView, showSwitch, save } = page;
    // The normal screens
    const NORMAL = {
        colors: { background: '#efe8d3', text: '#4c371c', button: '#4c371c', buttonText: '#faf6ec' },
        logo: 'original',
        layers: []
    };
    let state = null;

    const createRow = (name) => {
        const row = create('li', 'start-menu__row');
        const words = create('div');
        const title = create('h3', '', text('start_' + name));
        title.id = 'screens-start-' + name;
        const help = create('p', '', text('start_' + name + '_text'));
        const note = create('p', 'start-menu__hint');
        note.id = title.id + '-note';
        words.append(title, help, note);
        const button = create('button', 'qr-switch');
        Object.assign(button, { type: 'button', disabled: true });
        button.dataset.start = name;
        button.setAttribute('role', 'switch');
        button.setAttribute('aria-checked', 'false');
        button.setAttribute('aria-labelledby', title.id);
        button.setAttribute('aria-describedby', note.id);
        ['track', 'value'].forEach((part) => {
            const span = create('span', 'qr-switch__' + part);
            span.setAttribute('aria-hidden', 'true');
            button.append(span);
        });
        button.addEventListener('click', () =>
            save({ name: 'start_' + name, value: state.start.switches[name] ? 'off' : 'on' })
        );
        row.append(words, button);

        return { name, row, button, note };
    };
    const rows = ['strip', 'photo', 'gallery', 'lock', 'camera'].map(createRow);

    const getNote = (name) => {
        const { switches, hasStaffPanel, hasCamera, corner } = state.start;
        if (
            (name === 'strip' && switches.strip && !switches.photo) ||
            (name === 'photo' && switches.photo && !switches.strip)
        ) {
            return text('start_only');
        }
        if (name === 'lock' && !hasStaffPanel) {
            return text('start_lock_unused');
        }
        if (name === 'lock' && !switches.lock) {
            return text('start_lock_off', text('start_corner_' + corner));
        }
        if (name === 'camera' && !hasCamera) {
            return text('start_camera_unused');
        }

        return name === 'camera' && switches.camera ? text('start_camera_on') : '';
    };

    /** The start page of today in small, with the buttons that guests see */
    const createStart = () => {
        const { switches, buttons, message, hasStaffPanel, lockCorner } = state.start;
        const own = state.own.find(({ look, data }) => look === state.today && data) ?? state.view;
        const [data, urls] = own ? [own.data, own.urls] : [NORMAL, {}];
        const view = createView(data, urls, 'start');
        view.classList.add('screens-view--page');
        const group = view.querySelector('.screens-view__start');
        const box = (name, content = '') => create('span', 'screens-view__' + name, content);
        const createBox = (name, icon, label) => {
            const button = box(name);
            // The names of icons come from the settings.
            button.append(create('i', icon), ' ', label);

            return button;
        };
        group.querySelector('.screens-view__button').remove();
        if (message) {
            group.append(box('message', message));
        }
        const row = box('buttons');
        row.append(...buttons.map(({ label, icon }) => createBox('button', icon, label)));
        const bottom = box('bottom');
        bottom.append(...(buttons.length ? [row] : []));
        if (switches.gallery) {
            bottom.append(createBox('small-button', 'fa fa-image', settings.galleryLabel));
        }
        group.append(bottom);
        if (state.isCameraBehind) {
            const picture = create('img', 'screens-view__picture');
            Object.assign(picture, { src: settings.guests, alt: '' });
            view.classList.add('screens-view--camera');
            view.prepend(picture);
        }
        if (switches.lock && hasStaffPanel) {
            const lock = box('lock');
            lock.dataset.corner = lockCorner;
            lock.append(createIcon('lock'));
            view.append(lock);
        }

        return view;
    };

    const list = create('ul', 'start-menu__rows');
    list.append(...rows.map(({ row }) => row));
    const side = create('figure', 'start-menu__side');
    const place = create('div');
    side.append(place, create('figcaption', '', text('start_view')));
    const note = create('p', 'qr-note');
    note.append(createIcon('circle-info'), ' ', text('start_note'), ' ', text('start_video'));
    element.append(side, list, note);

    const show = (next) => {
        state = next;
        const { switches, hasCamera } = state.start;
        rows.forEach(({ name, button, note: words }) => {
            showSwitch(button, switches[name]);
            const hint = getNote(name);
            words.textContent = hint;
            words.hidden = hint === '';
            // The last button to start stays on. Without a webcam, the picture can only be turned off.
            button.disabled = hint === text('start_only') || (name === 'camera' && !hasCamera && !switches.camera);
        });
        place.replaceChildren(createStart());
    };

    return { show };
}
