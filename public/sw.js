/* Agent Workspace service worker: app-shell cache + content-free Web Push. */
const VERSION = 'aw-v1';
const SHELL = ['/offline.html', '/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png', '/favicon.svg'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);
    if (req.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }
    // Built assets are content-hashed: cache first.
    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/')) {
        event.respondWith(
            caches.match(req).then(
                (hit) =>
                    hit ||
                    fetch(req).then((res) => {
                        if (res.ok) {
                            const copy = res.clone();
                            caches.open(VERSION).then((c) => c.put(req, copy));
                        }

                        return res;
                    }),
            ),
        );

        return;
    }
    // Pages: always the network (data is live); show the offline page when there is none.
    if (req.mode === 'navigate') {
        event.respondWith(fetch(req).catch(() => caches.match('/offline.html')));
    }
});

// Push carries a title only (no content); tapping it opens the inbox.
self.addEventListener('push', (event) => {
    let title = 'Something needs you';
    let url = '/inbox';
    try {
        const data = event.data ? event.data.json() : {};
        title = data.title || title;
        url = data.url || url;
    } catch (e) {
        /* keep defaults */
    }
    event.waitUntil(
        self.registration.showNotification(title, {
            icon: '/icons/icon-192.png',
            badge: '/icons/icon-192.png',
            tag: 'needs-you',
            renotify: true,
            data: { url },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = (event.notification.data && event.notification.data.url) || '/inbox';
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            for (const w of windows) {
                if ('focus' in w) {
                    w.navigate(target);

                    return w.focus();
                }
            }

            return self.clients.openWindow(target);
        }),
    );
});
