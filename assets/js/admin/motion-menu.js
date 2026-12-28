/* exported createMotionMenu */
/*
 * The animation menu of the Booth Screens page (admin/screens). Staff choose the animation of each moment, or a set for
 * all of them. A tap saves the choice and plays it once. MotionUtility has the choices, api/screens.php saves them,
 * and assets/sass/motion/_choices.scss draws them, on the booth and in the small screens here.
 */
/**
 * @param {object} page What the page shares: element, dialog, settings, text(), create(), createButton(), createView(),
 *     openDialog(), and save()
 * @returns {{show: Function}} show() draws the state of api/screens.php
 */
// eslint-disable-next-line no-unused-vars
function createMotionMenu(page) {
    const { element, dialog, settings, text, create, createButton, createView, openDialog, save } = page;
    const MOMENTS = Object.keys(settings.motionValues);
    const SETS = Object.keys(settings.motionSets);
    const SHAPES = 14;
    const isReduced = matchMedia('(prefers-reduced-motion: reduce)');
    // The normal screens, for looks that have no content here
    const NORMAL = {
        colors: { background: '#efe8d3', text: '#4c371c', button: '#4c371c', buttonText: '#faf6ec' },
        logo: 'original',
        layers: []
    };
    let state = null;

    // ---------------------------------------------------------------- small screens

    const createShapes = () => {
        const scene = create('div', 'motion-scene');
        for (let index = 0; index < SHAPES; index++) {
            const shape = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            shape.setAttribute('viewBox', '0 0 24 24');
            shape.append(document.createElementNS('http://www.w3.org/2000/svg', 'use'));
            const place = create('i');
            place.append(shape);
            scene.append(place);
        }

        return scene;
    };
    const createCapture = (moment) => {
        const view = create('div', 'screens-view screens-view--capture');
        view.setAttribute('aria-hidden', 'true');
        const picture = create('img', 'screens-view__picture');
        picture.src = settings.guests;
        picture.alt = '';
        view.append(picture);
        if (moment === 'countdown') {
            const dial = create('span', 'screens-view__dial');
            dial.append(create('span', '', '3'));
            view.append(dial);
        } else if (moment === 'photo') {
            view.append(create('span', 'screens-view__light'));
        } else {
            const strip = create('span', 'screens-view__filmstrip');
            strip.append(...['', '2', '3', '4'].map((number) => create('span', '', number)));
            const photo = picture.cloneNode();
            photo.className = 'screens-view__photo';
            strip.firstChild.append(photo);
            view.append(strip);
        }

        return view;
    };
    /**
     * A small screen that can play one moment, or all moments of its page.
     * @param {string} moment One of MotionUtility::VALUES
     * @param {object} choices Values by moment. The others stay still.
     * @returns {HTMLElement} With play()
     */
    const createStage = (moment, choices) => {
        const own = state?.own.find(({ look, data }) => look === state.today && data);
        const [data, urls] = own ? [own.data, own.urls] : [NORMAL, {}];
        const pages = { start: 'start', button: 'start', scene: 'start', cards: 'menu', strip: 'result' };
        const view = pages[moment] ? createView(data, urls, pages[moment]) : createCapture(moment);
        view.classList.add('screens-view--motion');
        view.dataset.moment = moment;
        MOMENTS.forEach((name) => view.setAttribute('data-motion-' + name, choices[name] ?? 'none'));
        if (pages[moment] === 'start') {
            const scene = createShapes();
            scene.querySelectorAll('use').forEach((shape, index) => {
                // The star stands for everything that a screen can move.
                const kind = view.dataset.motionScene === 'screen' ? 'stars' : view.dataset.motionScene;
                const name = kind + '-' + ((index % 3) + 1);
                shape.setAttribute('href', settings.shapes + '#' + name);
            });
            view.querySelector('.screens-view__start').before(scene);
        }
        const timers = [];
        view.play = (ms = 5000) => {
            timers.forEach(clearTimeout);
            timers.length = 0;
            view.classList.remove('is-playing');
            const number = view.querySelector('.screens-view__dial > span');
            const showNumber = (value) => {
                const next = create('span', '', value);
                view.querySelector('.screens-view__dial > span').replaceWith(next);
            };
            // Starts all animations again
            void view.offsetWidth;
            view.classList.add('is-playing');
            if (number && !isReduced.matches) {
                ['3', '2', '1', '3'].forEach((value, index) =>
                    timers.push(setTimeout(() => showNumber(value), index * 800))
                );
            }
            timers.push(setTimeout(() => view.classList.remove('is-playing'), number ? 3000 : ms));
        };

        return view;
    };

    // ---------------------------------------------------------------- the menu

    const isSame = (first, second) => MOMENTS.every((moment) => first[moment] === second[moment]);
    const getSet = (choices) => SETS.find((name) => isSame(settings.motionSets[name], choices)) ?? null;
    const getSetName = (name) => text('anim_set_' + (name ?? 'own'));

    const off = create('p', 'qr-note', text('anim_off'));
    const reduced = create('p', 'qr-note', text('anim_reduced'));
    const inUse = create('p', 'motion-menu__used');
    inUse.setAttribute('role', 'status');
    const createChoice = (name, onClick) => {
        const button = create('button', 'motion-choice');
        button.type = 'button';
        button.disabled = true;
        button.setAttribute('aria-pressed', 'false');
        button.append(create('span', 'motion-choice__name', name));
        button.addEventListener('click', onClick);

        return button;
    };

    const setButtons = new Map(
        SETS.map((name) => {
            const button = createChoice(getSetName(name), () => {
                if (getSet(state.motion) !== name) {
                    save({ name: 'motion_set', value: name });
                }
            });
            button.append(create('span', 'motion-choice__text', text('anim_set_' + name + '_text')));

            return [name, button];
        })
    );
    const ownMix = create('p', 'motion-choice motion-choice--own');
    ownMix.append(
        create('span', 'motion-choice__name', getSetName(null)),
        create('span', 'motion-choice__text', text('anim_set_own_text'))
    );
    const tryButton = createButton(text('anim_try'), '', () => openVisit(), 'play');
    tryButton.disabled = true;

    const choiceButtons = [];
    const createMoment = (moment) => {
        const group = create('section', 'motion-moment');
        const title = create('h4', '', text('anim_' + moment));
        title.id = 'screens-motion-' + moment;
        const row = create('div', 'motion-menu__choices');
        row.setAttribute('role', 'group');
        row.setAttribute('aria-labelledby', title.id);
        settings.motionValues[moment].forEach((value) => {
            const button = createChoice(text('anim_value_' + value), () => {
                button.firstChild.play();
                if (state.motion[moment] !== value) {
                    save({ name: 'motion_' + moment, value });
                }
            });
            // Mouse and keyboard also show it before it is chosen.
            button.addEventListener('pointerenter', ({ pointerType }) => {
                if (pointerType === 'mouse' && !button.disabled) {
                    button.firstChild.play();
                }
            });
            button.addEventListener('focus', () => button.matches(':focus-visible') && button.firstChild.play());
            choiceButtons.push({ button, moment, value });
            row.append(button);
        });
        const hint = text('anim_' + moment + '_text');
        group.append(title, ...(hint === 'anim_' + moment + '_text' ? [] : [create('p', '', hint)]), row);

        return group;
    };

    // ---------------------------------------------------------------- one visit in large, nothing is saved

    // The moments of each page with its time
    const VISIT = [
        ['start', 4200],
        ['cards', 1900],
        ['countdown', 2400],
        ['photo', 900],
        ['filmstrip', 1500],
        ['strip', 3000]
    ];
    const openVisit = () => {
        let choices = state.motion;
        let timer = null;
        const box = create('div', 'motion-visit');
        const words = create('p', 'motion-visit__moment');
        const tabs = create('div', 'screens-form__tabs');
        const play = (step = 0) => {
            clearTimeout(timer);
            const [moment, ms] = VISIT[step];
            const view = createStage(moment, choices);
            box.replaceChildren(view);
            words.textContent = text('anim_' + moment);
            view.play(ms + 500);
            again.hidden = step < VISIT.length - 1;
            if (step < VISIT.length - 1) {
                timer = setTimeout(() => play(step + 1), ms);
            }
        };
        const again = createButton(text('anim_again'), ' qr-button--plain', () => play(), 'rotate-right');
        const use = createButton(text('anim_use_set'), '', () => {
            const name = getSet(choices);
            dialog.close();
            if (!isSame(choices, state.motion)) {
                save({ name: 'motion_set', value: name });
            }
        });
        const current = getSet(state.motion);
        const options = [...(current === null ? [[null, state.motion]] : []), ...Object.entries(settings.motionSets)];
        options.forEach(([name, values]) => {
            const tab = createButton(getSetName(name), ' qr-button--plain', () => choose(name, values));
            tab.dataset.set = name ?? 'own';
            tabs.append(tab);
        });
        const choose = (name, values) => {
            choices = values;
            tabs.querySelectorAll('button').forEach((tab) =>
                tab.setAttribute('aria-pressed', String(tab.dataset.set === (name ?? 'own')))
            );
            use.disabled = isSame(values, state.motion);
            play();
        };
        openDialog(text('anim_try'), [tabs, box, words], [again, use]);
        dialog.classList.add('screens__dialog--visit');
        choose(current, state.motion);
        dialog.addEventListener('close', () => clearTimeout(timer), { once: true });
    };

    // ---------------------------------------------------------------- start

    const sets = create('div', 'motion-menu__sets');
    sets.setAttribute('role', 'group');
    sets.setAttribute('aria-label', text('anim_sets'));
    sets.append(...setButtons.values(), ownMix);
    const head = create('div', 'motion-menu__head');
    const words = create('div');
    words.append(create('h3', '', text('anim_sets')), inUse);
    head.append(words, tryButton);
    const details = create('details', 'qr-guide motion-menu__moments');
    const summary = create('summary');
    summary.append(create('h3', '', text('anim_each')));
    details.append(summary, create('p', '', text('anim_each_text')), ...MOMENTS.map(createMoment));
    element.append(off, reduced, head, sets, details);

    let drawnLook = null;
    const show = (next) => {
        state = next;
        off.hidden = state.animations;
        reduced.hidden = !isReduced.matches;
        const current = getSet(state.motion);
        inUse.textContent = text('anim_used', getSetName(current));
        tryButton.disabled = false;
        setButtons.forEach((button, name) => {
            button.disabled = false;
            button.setAttribute('aria-pressed', String(name === current));
        });
        ownMix.classList.toggle('is-used', current === null);
        // An own screen gives the previews its colors and pictures.
        const look = state.today + ':' + (state.own.find((screen) => screen.look === state.today)?.token ?? '');
        choiceButtons.forEach(({ button, moment, value }) => {
            button.disabled = false;
            button.setAttribute('aria-pressed', String(state.motion[moment] === value));
            if (look !== drawnLook) {
                button.querySelector('.screens-view')?.remove();
                button.prepend(createStage(moment, { [moment]: value }));
            }
        });
        drawnLook = look;
    };

    return { show };
}
