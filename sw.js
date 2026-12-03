
const CACHE_NAME = 'taskflow-static-v2';

const STATIC_ASSETS = [
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js'
];

// Cài đặt Service Worker và lưu tài nguyên giao diện
self.addEventListener('install', event => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);

        for (const url of STATIC_ASSETS) {
            try {
                const response = await fetch(
                    new Request(url, { mode: 'no-cors' })
                );

                if (response && (response.ok || response.type === 'opaque')) {
                    await cache.put(url, response.clone());
                }
            } catch (error) {
                // Không có Internet thì vẫn tiếp tục cài đặt
            }
        }

        await self.skipWaiting();
    })());
});

// Kích hoạt Service Worker
self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const keys = await caches.keys();

        await Promise.all(
            keys
                .filter(key =>
                    key.startsWith('taskflow-static-') &&
                    key !== CACHE_NAME
                )
                .map(key => caches.delete(key))
        );

        await self.clients.claim();
    })());
});

// Lấy tài nguyên từ bộ nhớ đệm khi ngoại tuyến
self.addEventListener('fetch', event => {
    const request = event.request;

    if (request.method !== 'GET') return;

    const url = new URL(request.url);

    const isBootstrap =
        url.hostname === 'cdn.jsdelivr.net' &&
        url.pathname.includes('/bootstrap@5.3.3/');

    if (!isBootstrap) return;

    event.respondWith((async () => {
        const cache = await caches.open(CACHE_NAME);
        const cached = await cache.match(request);

        if (cached) {
            return cached;
        }

        try {
            const response = await fetch(request);

            if (response && (response.ok || response.type === 'opaque')) {
                await cache.put(request, response.clone());
            }

            return response;
        } catch (error) {
            return new Response('', {
                status: 503,
                statusText: 'Offline'
            });
        }
    })());
});
