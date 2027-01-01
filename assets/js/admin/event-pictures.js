/* globals stripsMath */
/* exported createEventPictures */
/*
 * Small pictures for the Events page (admin/events): strip designs with sample photos, and the screens of the guests.
 *
 * The screens are drawn like those of screens.js and start-menu.js. The styles are in admin-screens.scss.
 */
/**
 * @param {object} page What the page shares: settings, text(), create(), and createIcon()
 * @returns {{createDesign: Function, createView: Function, createStart: Function}}
 */
// eslint-disable-next-line no-unused-vars
function createEventPictures(page) {
    const { settings, text, create, createIcon } = page;
    // The normal screens
    const NORMAL = {
        colors: { background: '#efe8d3', text: '#4c371c', button: '#4c371c', buttonText: '#faf6ec' },
        logo: 'original',
        layers: []
    };
    const OVERLAY = 'overlay';
    const HEIGHT = 1800;

    const createPicture = (url, className) => {
        const picture = create('img', className);
        picture.alt = '';
        picture.src = url;

        return picture;
    };

    // ---------------------------------------------------------------- strip designs

    const mirror = (flip) => `scale(${/horizontal|both/.test(flip) ? -1 : 1}, ${/vertical|both/.test(flip) ? -1 : 1})`;
    const placeSample = (image, sample, slot) => {
        const isOnItsSide = Math.abs(settings.cameraRotation) % 180 === 90;
        const size = isOnItsSide ? { w: sample.h, h: sample.w } : sample;
        const place = stripsMath.placePhoto(size, slot);
        const scale = place.w / size.w;
        Object.assign(image.style, {
            width: sample.w * scale + 'px',
            height: sample.h * scale + 'px',
            left: slot.w / 2 + 'px',
            top: slot.h / 2 + 'px',
            transform:
                `translate(-50%, -50%) rotate(${slot.rotation}deg) translate(${place.x}px, ${place.y}px) ` +
                `${mirror(slot.flip)} rotate(${-settings.cameraRotation}deg) ${mirror(settings.cameraFlip)}`
        });
    };

    /**
     * A design as the Strip Designs page shows it, without filters and dates.
     *
     * @param {object} design From api/strips.php, or nothing if it cannot be shown
     * @param {number} height In pixels
     * @returns {HTMLElement}
     */
    const createDesign = (design, height) => {
        const frame = create('span', 'events-strip');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.height = height + 'px';
        if (!design?.data) {
            frame.classList.add('events-strip--broken');
            frame.style.width = height / 3 + 'px';
            frame.append(createIcon('triangle-exclamation'));

            return frame;
        }
        const { canvas, slots, renderLayer } = design.data;
        // A sideways design gets the width of an upright sheet.
        const scale = (height / HEIGHT) * (canvas.width > canvas.height ? 2 / 3 : 1);
        frame.style.height = canvas.height * scale + 'px';
        frame.style.width = canvas.width * scale + 'px';
        const picture = create('span', 'events-strip__picture');
        Object.assign(picture.style, {
            width: canvas.width + 'px',
            height: canvas.height + 'px',
            transform: `scale(${scale})`
        });
        const photos = slots.map((slot) => {
            const box = create('span', 'events-strip__photo');
            Object.assign(box.style, {
                left: slot.x + 'px',
                top: slot.y + 'px',
                width: slot.w + 'px',
                height: slot.h + 'px'
            });
            const sample = settings.samples[(slot.index - 1) % settings.samples.length];
            if (sample) {
                const image = createPicture(sample.url, '');
                placeSample(image, sample, slot);
                box.append(image);
            }

            return box;
        });
        const template = design.templateUrl ? [createPicture(design.templateUrl, 'events-strip__template')] : [];
        picture.append(...(renderLayer === OVERLAY ? [...photos, ...template] : [...template, ...photos]));
        frame.append(picture);

        return frame;
    };

    // ---------------------------------------------------------------- screens

    const getLight = (color) =>
        [0.2126, 0.7152, 0.0722].reduce((sum, share, index) => {
            const value = parseInt(color.slice(1 + 2 * index, 3 + 2 * index), 16) / 255;

            return sum + share * (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
        }, 0);
    // As ScreenDesignService::getStyle(): a logo with a white background needs a card on a dark screen.
    const needsCard = ({ logo, pictures, colors }) =>
        logo === 'original' && !pictures?.start && 1.05 / (getLight(colors.background) + 0.05) > settings.minContrast;

    /**
     * A guest screen in small.
     *
     * @param {object} data Content of screen.json
     * @param {object} urls Address of each picture in it
     * @param {string} which start, menu, or result
     * @returns {HTMLElement}
     */
    const createView = (data, urls, which) => {
        const view = create('div', 'screens-view screens-view--' + which);
        view.setAttribute('aria-hidden', 'true');
        ['background', 'text', 'button', 'buttonText'].forEach((name) =>
            view.style.setProperty('--view-' + name.toLowerCase(), data.colors[name])
        );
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

    /**
     * The start page as guests see it during the event.
     *
     * @param {object} event Its screen, start_page, shop_texts, and host_line
     * @param {Array} own The own screens from api/screens.php
     * @returns {HTMLElement}
     */
    const createStart = ({ screen, start_page: switches, shop_texts: hasShopTexts, host_line: hostLine }, own) => {
        const look = own.find((item) => item.look === screen && item.data) ??
            settings.looks.find((item) => item.look === screen)?.view ?? { data: NORMAL, urls: {} };
        const view = createView(look.data, look.urls, 'start');
        view.classList.add('screens-view--page');
        const name = ['strip', 'photo'].filter((button) => switches[button]).join(' ');
        const { buttons, message, hasStaffPanel, lockCorner } = settings.starts[name] ?? settings.starts['strip photo'];
        const box = (part, content = '') => create('span', 'screens-view__' + part, content);
        const createBox = (part, icon, label) => {
            const button = box(part);
            // The names of icons come from the settings.
            button.append(create('i', icon), ' ', label);

            return button;
        };
        const group = view.querySelector('.screens-view__start');
        group.querySelector('.screens-view__button').remove();
        if (message) {
            group.append(box('message', message));
        }
        const row = box('buttons');
        row.append(...(name ? buttons : []).map(({ label, icon }) => createBox('button', icon, label)));
        const bottom = box('bottom');
        bottom.append(...(row.children.length ? [row] : []));
        if (switches.gallery) {
            bottom.append(createBox('small-button', 'fa fa-image', settings.galleryLabel));
        }
        if (hasShopTexts) {
            settings.shopTexts.forEach((words) => group.append(box('host-line', words)));
        }
        if (hostLine) {
            // As template/components/start.host.php: between the logo and the buttons
            group.append(box('host-line', hostLine));
        }
        group.append(bottom);
        if (settings.isCameraBehind) {
            view.classList.add('screens-view--camera');
            view.prepend(createPicture(settings.guests, 'screens-view__picture'));
        }
        if (switches.lock && hasStaffPanel) {
            const lock = box('lock');
            lock.dataset.corner = lockCorner;
            lock.append(createIcon('lock'));
            view.append(lock);
        }
        // The picture has no words for a screen reader, so its figure says what it is.
        const figure = create('figure', 'events-start');
        figure.append(view, create('figcaption', '', text('preview')));

        return figure;
    };

    return { createDesign, createView, createStart };
}
