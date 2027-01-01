import { router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { json } from '@/lib/http';
import {
    key,
    read,
    recent,
    subscribe,
    unsubscribe,
} from '@/routes/notifications';
import type { NotificationRow } from '@/types';

/**
 * install : iPhone hors écran d'accueil, où Safari n'offre pas les notifications.
 * lost : autorisées, mais cet appareil n'est plus inscrit.
 */
export type PushState =
    | 'loading'
    | 'unsupported'
    | 'install'
    | 'off'
    | 'on'
    | 'denied';

const items = ref<NotificationRow[] | null>(null);
const unread = ref(0);
const failed = ref(false);
const push = ref<PushState>('loading');

function setUnread(n: number): void {
    unread.value = n;
    const badge = navigator as Navigator & {
        setAppBadge?: (n: number) => Promise<void>;
        clearAppBadge?: () => Promise<void>;
    };
    void (n ? badge.setAppBadge?.(n) : badge.clearAppBadge?.())?.catch(
        () => {},
    );
}

async function refresh(): Promise<void> {
    try {
        const data = await json<{ unread: number; items: NotificationRow[] }>(
            recent(),
        );
        items.value = data.items;
        setUnread(data.unread);
        failed.value = false;
    } catch {
        failed.value = true;
    }
}

async function readAll(): Promise<void> {
    await json(read());
    items.value = items.value?.map((n) => ({ ...n, read: true })) ?? null;
    setUnread(0);
}

const supported = () =>
    'serviceWorker' in navigator &&
    'PushManager' in window &&
    'Notification' in window;

async function subscription(): Promise<PushSubscription | null> {
    if (!supported()) {
        return null;
    }

    const worker = await navigator.serviceWorker.getRegistration('/');

    return (await worker?.pushManager.getSubscription()) ?? null;
}

const save = (s: PushSubscription) => json(subscribe(), s.toJSON());

async function detect(): Promise<void> {
    if (!supported()) {
        const apple =
            /iPhone|iPad/.test(navigator.userAgent) ||
            (navigator.userAgent.includes('Macintosh') &&
                navigator.maxTouchPoints > 1);
        push.value = apple ? 'install' : 'unsupported';

        return;
    }

    if (Notification.permission === 'denied') {
        push.value = 'denied';

        return;
    }

    push.value =
        Notification.permission === 'granted' && (await subscription())
            ? 'on'
            : 'off';
}

/** À appeler depuis un appui : iOS refuse la demande d'autorisation sinon. */
async function enable(): Promise<void> {
    const permission = await Notification.requestPermission();

    if (permission !== 'granted') {
        await detect();

        return;
    }

    await navigator.serviceWorker.register('/sw.js');
    const worker = await navigator.serviceWorker.ready;
    const current =
        (await worker.pushManager.getSubscription()) ??
        (await worker.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: (await json<{ key: string }>(key())).key,
        }));
    await save(current);
    push.value = 'on';
}

/** Coupe cet appareil : côté serveur d'abord, pour ne laisser aucun envoi vers lui. */
async function disable(): Promise<void> {
    const current = await subscription();

    if (current) {
        await json(unsubscribe(), { endpoint: current.endpoint });
        await current.unsubscribe();
    }

    await detect();
}

/** Une seule fois, par la cloche. Renvoie de quoi tout arrêter. */
function start(): () => void {
    setUnread(usePage().props.unread);
    const off = router.on('navigate', (event) =>
        setUnread(event.detail.page.props.unread as number),
    );
    const visible = () => {
        if (document.visibilityState === 'visible') {
            void refresh();
        }
    };
    const timer = setInterval(visible, 60_000);
    document.addEventListener('visibilitychange', visible);
    const message = (event: MessageEvent<string | { open: string }>) => {
        if (typeof event.data === 'object' && event.data.open) {
            router.visit(event.data.open);
        } else {
            void refresh();
        }
    };

    if (supported()) {
        navigator.serviceWorker.addEventListener('message', message);
    }

    // L'inscription suit la session : après un changement de compte ou un retrait, elle est remise à jour ici.
    void detect().then(async () => {
        if (push.value === 'on') {
            await navigator.serviceWorker.register('/sw.js');
            const current = await subscription();

            if (current) {
                await save(current).catch(() => {});
            }
        }
    });

    return () => {
        off();
        clearInterval(timer);
        document.removeEventListener('visibilitychange', visible);

        if (supported()) {
            navigator.serviceWorker.removeEventListener('message', message);
        }
    };
}

export const useNotifications = () => ({
    items,
    unread,
    failed,
    push,
    refresh,
    readAll,
    enable,
    disable,
    start,
});
