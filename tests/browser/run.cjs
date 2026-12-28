/*
 * Runs the pages in this folder in headless Chromium and checks their #result text.
 * Page names as arguments run only those pages: npm run test:browser -- capture-cancel.html
 */
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const types = {
    '.css': 'text/css',
    '.html': 'text/html',
    '.jpg': 'image/jpeg',
    '.js': 'text/javascript',
    '.json': 'application/json',
    '.mjs': 'text/javascript',
    '.png': 'image/png',
    '.svg': 'image/svg+xml'
};

const server = http.createServer((request, response) => {
    // Behaves like a server that is not running
    if (request.url.startsWith('/unreachable/')) {
        request.socket.destroy();
        return;
    }
    const file = path.join(root, decodeURIComponent(new URL(request.url, 'http://localhost').pathname));
    if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
        response.writeHead(404).end();
        return;
    }
    response.writeHead(200, {
        'Cache-Control': 'no-store',
        'Content-Type': types[path.extname(file)] || 'application/octet-stream'
    });
    fs.createReadStream(file).pipe(response);
});

async function main() {
    const names = process.argv.slice(2);
    const pages = fs
        .readdirSync(__dirname)
        .filter((name) => name.endsWith('.html') && (names.length === 0 || names.includes(name)));
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || undefined });
    let failed = 0;

    for (const name of pages) {
        const page = await browser.newPage({
            reducedMotion: name.includes('reduced-motion') ? 'reduce' : 'no-preference'
        });
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        let text = '';
        try {
            await page.goto(`http://127.0.0.1:${server.address().port}/tests/browser/${name}`);
            await page.waitForFunction(
                () => /^(PASS|FAIL)/.test(document.getElementById('result')?.textContent.trim() ?? ''),
                null,
                { timeout: 40000 }
            );
            text = (await page.textContent('#result')).trim();
        } catch (error) {
            text = `FAIL: no result (${error.message.split('\n')[0]})`;
        }
        if (!text.startsWith('PASS')) {
            failed++;
            text += errors.length ? `\n    ${errors.join('\n    ')}` : '';
        }
        console.log(`${name}: ${text}`);
        await page.close();
    }

    await browser.close();
    server.close();
    console.log(`${pages.length - failed} of ${pages.length} passed`);
    process.exitCode = failed || pages.length === 0 ? 1 : 0;
}

main().catch((error) => {
    console.error(error);
    process.exit(1);
});
