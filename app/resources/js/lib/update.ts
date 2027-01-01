import { router } from '@inertiajs/vue3';
import { confirm, secure } from '@/composables/useDialogs';
import { show, store } from '@/routes/update';

/** Demande l'accord puis lance l'installation. Sa progression s'affiche dans Paramètres › Mise à jour. */
export async function installUpdate(
    version: string | null,
    target: string,
): Promise<void> {
    const ok = await confirm({
        title: `Installer ${target} ?`,
        text: 'La base est d’abord sauvegardée. Si la sauvegarde échoue, rien n’est installé. DomainPilot sera ensuite indisponible quelques secondes.',
        action: 'Mettre à jour',
    });

    if (ok) {
        await secure(() =>
            router.post(
                store().url,
                { version },
                { onSuccess: () => router.visit(show().url) },
            ),
        );
    }
}
