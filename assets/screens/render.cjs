/*
 * Makes the files behind "Download" on the Booth Screens page: resources/screens/<id>/ with screen.json and pictures.
 * Guests see the looks of the app with their own styles (assets/sass/season-*.scss). These files show the same art as
 * pictures of 1920 x 1080 px, so staff can change them. Run it after "npm run build:gulp" when a look changes:
 *
 *     node assets/screens/render.cjs [id ...]
 *
 * The guide pictures need a running booth with a strip menu and one strip design:
 *
 *     node assets/screens/render.cjs --guides http://localhost/
 */
const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const target = path.join(root, 'resources/screens');
const WAVES = ['move-1', 'move-2', 'move-3'].map((part) => [part, 'wave']);
const CREAM = '#efe8d3';

/*
 * colors: background, text, button, buttonText. A screen file has one set for all pages.
 * layers: parts of the start page that move or lie in front of something that moves, from back to front. All other
 * parts are in start.png.
 */
const looks = {
    'christmas-a': {
        name: 'Maligayang Pasko',
        colors: ['#8c2a21', CREAM, CREAM, '#641b16'],
        logo: 'cream',
        layers: [
            ['move-2', 'fall'],
            ['motif', 'sway'],
            ['words', 'none']
        ],
        // The look has a light strip menu and a dark start page. With one text color, all pages have to be dark.
        isDark: true,
        // The column of the menu ends in the middle of the parol, which needs a light page beside it.
        style: `.stage--designs::before {
            width: 16vw !important;
            background: url('../img/seasons/christmas-a/parol.svg') 50% 24vh / 88% auto no-repeat,
                linear-gradient(${CREAM}, ${CREAM}) 50% 0 / 1.5px 25vh no-repeat,
                url('../img/seasons/christmas-a/snow-column.svg') 50% 0 / cover no-repeat !important;
        }`
    },
    'christmas-b': {
        name: 'Mistletoe',
        colors: ['#7a221c', CREAM, CREAM, '#641b16'],
        logo: 'cream',
        layers: [
            ['back', 'sway'],
            ['motif', 'sway']
        ],
        isDark: true,
        replace: { mistletoe: 'mistletoe-light', twig: 'twig-light' }
    },
    'christmas-c': {
        name: 'Silent Night',
        colors: ['#641b16', '#faf6ec', '#8a2a20', '#faf6ec'],
        logo: 'original',
        layers: [
            ['move-2', 'fall'],
            ['move-3', 'drift'],
            ['motif', 'none'],
            ['words', 'none']
        ]
    },
    'halloween-a': {
        name: 'Happy Halloween',
        colors: ['#17130c', CREAM, '#d9b36a', '#17130c'],
        logo: 'cream-gold',
        layers: [
            ['move-1', 'twinkle'],
            ['move-2', 'twinkle'],
            ['motif', 'sway']
        ]
    },
    'halloween-b': {
        name: 'Moonlight',
        colors: ['#17130c', CREAM, '#df7b3a', '#17130c'],
        logo: 'cream-orange',
        layers: ['move-1', 'move-2', 'move-3'].map((part) => [part, 'drift'])
    },
    'halloween-c': {
        name: 'Star Web',
        colors: ['#17130c', CREAM, '#d9b36a', '#17130c'],
        logo: 'cream-gold',
        layers: [
            ['move-1', 'twinkle'],
            ['move-2', 'twinkle'],
            ['motif', 'sway']
        ]
    },
    'summer-a': {
        name: 'Sun',
        colors: [CREAM, '#4c371c', '#b94a2d', '#ffffff'],
        logo: 'original',
        layers: WAVES
    },
    'summer-b': {
        name: 'Surf',
        colors: ['#e4d0a6', '#4c371c', '#b94a2d', '#ffffff'],
        logo: 'cream',
        layers: [['motif', 'sway'], ...WAVES]
    },
    'summer-c': {
        name: 'Beach',
        colors: [CREAM, '#4c371c', '#b94a2d', '#ffffff'],
        logo: 'original',
        // Cut at two edges, so it floats instead of turning
        layers: [['motif', 'drift']]
    }
};

const css = (name) =>
    `<link rel="stylesheet" href="${pathToFileURL(path.join(root, 'resources/css', name + '.css'))}">`;
const parts = ['back', 'move-1', 'move-2', 'move-3', 'motif', 'words'];
const createPage = (id, look, style) => `<!doctype html><html data-season="${id}" data-animations="off"><head>
    ${css('framework')}<style>${style}</style>
    <style>
        ${look.isDark ? `.stage--designs, .stage--result { --stage-background: ${look.colors[0]} !important; }` : ''}
        ${look.style ?? ''}
        .stage { opacity: 1 !important; }
        [data-only] { background: transparent !important; --stage-background: transparent !important; }
        [data-only] .season-art span { visibility: hidden; }
        ${parts.map((part) => `[data-only='${part}'] .season-art__${part}`).join()} { visibility: visible !important; }
    </style></head><body>
    <div class="stage stage--start stage--active" data-stage="start"><div class="season-art">
        ${parts.map((part) => `<span class="season-art__${part}"></span>`).join('')}</div></div>
    <div class="stage stage--designs" data-stage="menu"></div>
    <div class="stage stage--result" data-stage="result"><div class="stage-inner stage-result">
        <div class="stage-result__picture"></div><div class="stage-result__panel"></div></div></div>
    </body></html>`;

const renderLook = async (browser, id) => {
    const look = looks[id];
    const folder = path.join(target, id);
    fs.rmSync(folder, { recursive: true, force: true });
    fs.mkdirSync(folder, { recursive: true });
    const page = await browser.newPage({ viewport: { width: 1920, height: 1080 } });
    // From a file, so the page may load the pictures.
    const file = path.join(root, 'resources/css', `.render-${id}.html`);
    // Only the start page already has the parts for a dark page.
    let style = fs.readFileSync(path.join(root, 'resources/css', `season-${id}.css`), 'utf8');
    for (const [from, to] of Object.entries(look.replace ?? {})) {
        style = style.replaceAll(`/${from}.svg`, `/${to}.svg`);
    }
    try {
        fs.writeFileSync(file, createPage(id, look, style));
        await page.goto(pathToFileURL(file).href);
        const shoot = async (name) => {
            await page.evaluate(() => document.fonts.ready);
            await page.waitForTimeout(150);
            await page.screenshot({ path: path.join(folder, name), omitBackground: true });
        };
        const layers = [];
        for (const [part, motion] of look.layers) {
            await page.evaluate((only) => {
                document.querySelector('[data-stage="start"]').dataset.only = only;
                document.documentElement.style.background = 'transparent';
                document.body.style.background = 'transparent';
            }, part);
            layers.push({ picture: `layer-${layers.length + 1}.png`, motion });
            await shoot(layers.at(-1).picture);
        }
        await page.evaluate(
            (moving) => {
                delete document.querySelector('[data-stage="start"]').dataset.only;
                moving.forEach((part) => document.querySelector('.season-art__' + part).remove());
            },
            look.layers.map(([part]) => part)
        );
        await shoot('start.png');
        for (const name of ['menu', 'result']) {
            await page.evaluate((stage) => {
                document
                    .querySelectorAll('.stage')
                    .forEach((element) => element.classList.toggle('stage--active', element.dataset.stage === stage));
            }, name);
            await shoot(name + '.png');
        }
        const [background, text, button, buttonText] = look.colors;
        const data = {
            schemaVersion: 1,
            id,
            name: look.name,
            season: id.split('-')[0],
            colors: { background, text, button, buttonText },
            logo: look.logo,
            pictures: { start: 'start.png', menu: 'menu.png', result: 'result.png' },
            layers
        };
        fs.writeFileSync(path.join(folder, 'screen.json'), JSON.stringify(data, null, 2) + '\n');
        console.log(id);
    } finally {
        fs.rmSync(file, { force: true });
        await page.close();
    }
};

(async () => {
    const [first, ...rest] = process.argv.slice(2);
    const browser = await chromium.launch();
    if (first === '--guides') {
        await require('./guides.cjs')(browser, rest[0], path.join(target, 'guides'));
    } else {
        const wanted = [first, ...rest].filter(Boolean);
        for (const id of Object.keys(looks).filter((name) => !wanted.length || wanted.includes(name))) {
            await renderLook(browser, id);
        }
    }
    await browser.close();
})();
