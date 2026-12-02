const CACHE_NAME = 'karaoke-static-v1';
const STATIC_ASSETS = [
    './assets/css/style.css',
    './assets/js/app.js',
    './assets/icons/icon.svg',
    './manifest.json',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)).catch(() => {})
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);
    // Always hit the network for live PHP API & pages so queue state is never stale
    if (url.pathname.endsWith('.php') || url.pathname.endsWith('/')) {
        return;
    }

    // Network-first with cache fallback for static assets
    event.respondWith(
        fetch(req)
            .then((res) => {
                if (res.ok && url.origin === self.location.origin) {
                    const copy = res.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(req, copy)).catch(() => {});
                }
                return res;
            })
            .catch(() => caches.match(req))
    );
});
