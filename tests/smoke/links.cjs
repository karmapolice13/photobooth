/**
 * Opens a running booth, follows every link of its pages and guides, and reports all that do not open.
 *
 * node tests/smoke/links.cjs http://localhost:8080 [user password]
 *
 * Run it on the unpacked ZIP of a release with tests/smoke/apache-windows.conf. A web server on Linux opens
 * more than the one of the Windows setup, so it hides links that are broken on the booth.
 */
const { chromium } = require('playwright');

const [base, user, password] = process.argv.slice(2);
if (!base) {
    throw new Error('The address of the booth is missing.');
}
const { origin } = new URL(base);
const START = ['/', '/login/', '/admin/', '/manual/', '/faq/', '/welcome/'];
// These do something or end the session, so nobody follows them here.
const SKIP = /logout|\/api\/|captureconfig|\/(phpinfo|chromacapture)|\.(zip|jpe?g|png|svg|gif)$/i;

(async () => {
    const browser = await chromium.launch();
    const page = await (await browser.newContext()).newPage();
    if (user) {
        await page.goto(origin + '/login/');
        await page.fill('#username', user);
        await page.fill('#password', password);
        await page.click('input[type=submit]');
        await page.waitForLoadState();
    }

    const from = new Map(START.map((path) => [origin + path, 'start']));
    const broken = [];
    // The map grows while it is read, until no page has a new link.
    for (const [url, source] of from) {
        const response = await page.request.get(url);
        if (response.status() >= 400) {
            broken.push(`${response.status()} ${url} (linked from ${source})`);
            continue;
        }
        if (!/text\/html/.test(response.headers()['content-type'] ?? '')) {
            continue;
        }
        const links = await page.evaluate(
            ({ html, address }) => {
                const page = new DOMParser().parseFromString(html, 'text/html');
                return Array.from(page.querySelectorAll('a[href]'), (link) => {
                    const target = URL.parse(link.getAttribute('href'), address);
                    return target ? target.href.split('#')[0] : '';
                });
            },
            { html: await response.text(), address: response.url() }
        );
        for (const link of links) {
            if (link.startsWith(origin + '/') && !SKIP.test(link) && !from.has(link)) {
                from.set(link, url);
            }
        }
    }
    await browser.close();

    broken.forEach((line) => console.log('FAIL ' + line));
    console.log(`${from.size - broken.length} of ${from.size} links open`);
    process.exit(broken.length ? 1 : 0);
})();
