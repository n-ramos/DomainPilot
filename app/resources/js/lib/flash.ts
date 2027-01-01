import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import type { FlashToast, OnceSecret } from '@/types';

/** Secret à afficher une seule fois ; jamais écrit ailleurs que dans cette fenêtre. */
export const onceSecret = ref<OnceSecret | null>(null);

/** Une erreur reste affichée jusqu'à sa fermeture ; la même ne s'empile pas. */
export const notifyError = (message: string): string | number =>
    toast.error(message, { id: message, duration: Infinity });

const OFFLINE =
    'Le serveur ne répond pas. Vérifie ta connexion, puis réessaie.';

export function initializeFlash(): void {
    router.on('flash', (event) => {
        const flash = event.detail.flash as {
            toast?: FlashToast;
            once?: OnceSecret;
        };

        if (flash.toast) {
            if (flash.toast.type === 'error') {
                notifyError(flash.toast.message);
            } else {
                toast[flash.toast.type](flash.toast.message);
            }
        }

        if (flash.once) {
            onceSecret.value = flash.once;
        }
    });
    router.on('networkError', () => {
        notifyError(OFFLINE);
    });
    router.on('success', () => {
        toast.dismiss(OFFLINE);
    });
}
