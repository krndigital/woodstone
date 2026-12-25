// WoodStone service worker: makes the app installable on waiter phones and tablets (FR-2.1).
// It never caches pages or data — orders and bills always come live from the server.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) =>
    event.waitUntil(self.clients.claim()),
);
self.addEventListener('fetch', () => {});

// Tapping a call / food-ready notification brings the app to the front.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((list) =>
                list.length ? list[0].focus() : self.clients.openWindow('/pos'),
            ),
    );
});
