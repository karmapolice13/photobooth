/*
 * Draws the seasonal strip designs: assets/strips/<id>.svg to resources/strips/<id>/template.png.
 * The photo areas become see-through. Run it after changing a picture: node assets/strips/render.cjs [id ...]
 */
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const target = path.resolve(__dirname, '../../resources/strips');

(async () => {
    const wanted = process.argv.slice(2);
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 600, height: 1800 } });
    for (const file of fs.readdirSync(__dirname).filter((name) => name.endsWith('.svg'))) {
        const id = path.basename(file, '.svg');
        if (wanted.length && !wanted.includes(id)) {
            continue;
        }
        const svg = fs
            .readFileSync(path.join(__dirname, file), 'utf8')
            .replace(
                /href="(logo-[a-z-]+\.png)"/,
                (match, name) => `href="data:image/png;base64,${fs.readFileSync(path.join(__dirname, name), 'base64')}"`
            );
        await page.setContent(`<style>body { margin: 0 } svg { display: block }</style>${svg}`);
        await page.waitForTimeout(150);
        await page.screenshot({ path: path.join(target, id, 'template.png'), omitBackground: true });
        console.log(id);
    }
    await browser.close();
})();
