// Notifications uniquement : aucune page ni donnée n'est mise en cache.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let data = {};

    try {
        data = event.data?.json() ?? {};
    } catch {
        // Contenu illisible : iOS exige tout de même une notification visible.
    }

    event.waitUntil(
        Promise.all([
            self.registration.showNotification(data.title ?? 'DomainPilot', {
                body: data.body ?? 'Une nouvelle notification t’attend.',
                tag: data.tag,
                renotify: Boolean(data.tag),
                icon: '/icones/icone-192.png',
                lang: 'fr',
                data: { url: data.url ?? '/notifications' },
            }),
            self.navigator.setAppBadge?.(data.unread ?? 1).catch(() => {}),
            self.clients
                .matchAll({ type: 'window' })
                .then((pages) => pages.forEach((p) => p.postMessage('notification'))),
        ]),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data?.url ?? '/notifications', self.location.origin);

    if (url.origin !== self.location.origin) {
        return;
    }

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(async (pages) => {
            const page = pages[0];

            if (!page) {
                return self.clients.openWindow(url.href);
            }

            // La page ouvre elle-même le lien, pour laisser l'utilisateur garder une saisie en cours.
            await page.focus();
            page.postMessage({ open: url.pathname });
        }),
    );
});
