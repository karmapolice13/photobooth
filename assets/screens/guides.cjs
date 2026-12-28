/*
 * Draws the guide pictures of the Booth Screens page: where the booth puts the logo, the buttons, and the photos.
 * The areas are measured on the real pages, so run it again when their layout changes. See render.cjs.
 */
const fs = require('node:fs');
const path = require('node:path');

const PAGES = {
    start: {
        title: 'Start page',
        areas: [
            ['.stage--start .logo', 'Logo'],
            ['.button--start', 'Start button'],
            ['.stage--start .staff-lock', 'Staff']
        ]
    },
    menu: {
        title: 'Strip menu',
        areas: [
            ['.stage--designs .capture-cancel', 'Back'],
            ['.strip-menu__title', 'Title'],
            ['.strip-menu__row', 'Strip designs. With many designs, they fill the whole width.']
        ]
    },
    result: {
        title: 'Result',
        areas: [
            ['.stage-result__picture', 'Finished strip, and the code for the download beside it'],
            ['.stage-result__panel', 'Buttons']
        ]
    }
};

module.exports = async (browser, url, folder) => {
    fs.mkdirSync(folder, { recursive: true });
    const page = await browser.newPage({ viewport: { width: 1920, height: 1080 } });
    await page.goto(url);
    await page.waitForTimeout(1000);
    for (const [name, { title, areas }] of Object.entries(PAGES)) {
        if (name === 'menu') {
            await page.click('.button--start');
            await page.waitForSelector('.strip-card');
        } else if (name === 'result') {
            await page.evaluate(() => {
                document
                    .querySelectorAll('.stage')
                    .forEach((stage) => stage.classList.toggle('stage--active', stage.dataset.stage === 'result'));
            });
        }
        await page.waitForTimeout(800);
        const boxes = await page.evaluate(
            (list) =>
                list.flatMap(([selector, label]) => {
                    const element = document.querySelector(selector);
                    const box = element?.getBoundingClientRect();
                    return box?.width ? [{ label, x: box.x, y: box.y, w: box.width, h: box.height }] : [];
                }),
            areas
        );
        const drawing = await browser.newPage({ viewport: { width: 1920, height: 1080 } });
        await drawing.setContent(`<style>
            body { margin: 0; background: #f6f4ec; font: 600 34px sans-serif; color: #2c2a24; }
            div { position: absolute; box-sizing: border-box; display: grid; place-items: center; text-align: center;
                border: 4px dashed #a3231b; border-radius: 16px; background: rgb(163 35 27 / 12%); }
            .small { font-size: 18px; }
            p { position: absolute; left: 0; right: 0; bottom: 12px; margin: 0; text-align: center; font-size: 26px; }
        </style>
        ${boxes
            .map(
                ({ label, x, y, w, h }) =>
                    `<div class="${w < 130 ? 'small' : ''}" style="left:${x}px;top:${y}px;width:${w}px;height:${h}px">${label}</div>`
            )
            .join('')}
        <p>${title}, 1920 x 1080 px. Keep the marked areas calm. Take this guide out before you download.</p>`);
        await drawing.screenshot({ path: path.join(folder, `guide-${name}.png`) });
        await drawing.close();
        console.log('guide-' + name, JSON.stringify(boxes));
    }
    await page.close();
};
