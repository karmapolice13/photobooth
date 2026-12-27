/* eslint n/no-unsupported-features/node-builtins: "off" */
/*
 * Offline cache of the booth. It has to stay in this folder, because it only works for pages below it.
 *
 * - Pages always come from the server. If it does not answer, offline.html waits for it and continues.
 * - Program files with a version in their address come from the cache.
 * - Photos, private files, settings, and requests to api/ are never stored.
 *
 * Raise VERSION after changing offline.html, a file in PRECACHE, or the way files are stored.
 */
const VERSION = 2;
const SCOPE = new URL(self.registration.scope).pathname;
const PREFIX = 'photobooth:' + SCOPE + ':';
const SHELL_CACHE = PREFIX + 'shell:' + VERSION;
const ASSET_CACHE = PREFIX + 'assets:' + VERSION;
const OFFLINE_PAGE = 'offline.html';
const PRECACHE = [
    OFFLINE_PAGE,
    'resources/fonts/dosis/dosis-v32-latin-regular.woff2',
    'resources/img/brand/logo.png',
    'resources/img/brand/banner.png',
    'resources/img/brand/background.svg',
    'resources/img/brand/icon-192.png'
];
const ASSET_FOLDERS = ['resources/', 'node_modules/'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        (async () => {
            const cache = await caches.open(SHELL_CACHE);
            await cache.addAll(PRECACHE.map((file) => new Request(SCOPE + file, { cache: 'reload' })));
            await self.skipWaiting();
        })()
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            const names = await caches.keys();
            await Promise.all(
                names
                    .filter((name) => name.startsWith(PREFIX) && name !== SHELL_CACHE && name !== ASSET_CACHE)
                    .map((name) => caches.delete(name))
            );
            await self.clients.claim();
        })()
    );
});

const openPage = async (request, isManualReload) => {
    let response;
    try {
        response = await fetch(request);
    } catch {
        response = null;
    }
    // A proxy answers with 502 to 504 while PHP is not running.
    if (response === null || (response.status >= 502 && response.status <= 504)) {
        const page = await caches.match(SCOPE + OFFLINE_PAGE, { cacheName: SHELL_CACHE });

        return page ?? response ?? Response.error();
    }
    if (isManualReload) {
        await caches.delete(ASSET_CACHE).catch(() => false);
    }

    return response;
};

// The parameter r only forces a new download, so it must not create another copy.
const getAssetKey = (url) => {
    const version = url.searchParams.get('v');

    return url.origin + url.pathname + (version ? '?v=' + encodeURIComponent(version) : '');
};

const storeAsset = async (key, response) => {
    try {
        const cache = await caches.open(ASSET_CACHE);
        await cache.put(key, response);
        // Only the newest version of a file is kept.
        const copies = await cache.keys(key, { ignoreSearch: true, ignoreVary: true });
        await Promise.all(copies.filter((copy) => copy.url !== key).map((copy) => cache.delete(copy)));
    } catch {
        // A full disk must not stop the booth.
    }
};

const loadAsset = async (event, url) => {
    const key = getAssetKey(url);
    const find = () => caches.match(key, { cacheName: ASSET_CACHE, ignoreVary: true }).catch(() => undefined);

    if (url.searchParams.has('v')) {
        const cached = await find();
        if (cached) {
            return cached;
        }
    }

    try {
        const response = await fetch(event.request);
        if (response.status === 200 && response.type === 'basic' && !response.redirected) {
            event.waitUntil(storeAsset(key, response.clone()));
        }

        return response;
    } catch (error) {
        const cached = await find();
        if (cached) {
            return cached;
        }
        const shell = await caches.match(url.origin + url.pathname, { cacheName: SHELL_CACHE });
        if (shell) {
            return shell;
        }
        throw error;
    }
};

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin || !url.pathname.startsWith(SCOPE)) {
        return;
    }
    const path = url.pathname.slice(SCOPE.length);

    if (request.mode === 'navigate') {
        // Downloads also count as navigation.
        if (!path.startsWith('api/')) {
            event.respondWith(openPage(request, url.searchParams.has('refresh')));
        }
    } else if (ASSET_FOLDERS.some((folder) => path.startsWith(folder)) && !request.headers.has('range')) {
        event.respondWith(loadAsset(event, url));
    }
});
