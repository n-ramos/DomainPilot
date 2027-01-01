import { router } from '@inertiajs/vue3';

const lost = () =>
    !document.activeElement || document.activeElement === document.body;
const content = () =>
    document.getElementById('contenu')?.focus({ preventScroll: true });

function restore(el: HTMLElement): void {
    const invalid = el
        .closest('form')
        ?.querySelector<HTMLElement>('[aria-invalid=true]');

    if (el.isConnected && !el.matches(':disabled')) {
        (invalid ?? el).focus();
    } else {
        content();
    }
}

/** À appeler avant une requête hors Inertia ; la fonction rendue s'appelle une fois la réponse affichée. */
export function keepFocus(): () => void {
    const el = document.activeElement as HTMLElement | null;

    return () =>
        setTimeout(() => {
            if (el && el !== document.body && lost()) {
                restore(el);
            }
        });
}

/** La fenêtre fermée a pu être ouverte par un élément disparu depuis. */
export const rescueFocus = () => setTimeout(() => lost() && content());

/**
 * Un bouton désactivé pendant l'envoi, un élément retiré ou un changement de page rendent le focus au
 * document : le clavier repart du haut et rien n'est annoncé. On le rend ici, pour toutes les pages.
 */
export function initializeFocus(): void {
    let last: HTMLElement | null = null;
    let path = location.pathname;

    router.on('start', () => {
        // Une actualisation automatique peut démarrer alors que le bouton pressé est encore désactivé.
        if (!lost()) {
            last = document.activeElement as HTMLElement;
        }
    });
    router.on('finish', (event) => {
        // Après le rendu : le formulaire vient de réactiver ses boutons et d'afficher ses erreurs.
        setTimeout(() => {
            if (!last || !lost()) {
                last = null;

                return;
            }

            // Une lecture automatique s'est terminée avant l'action du bouton pressé.
            if (
                last.matches(':disabled') &&
                event.detail.visit.method === 'get'
            ) {
                return;
            }

            restore(last);
            last = null;
        });
    });
    router.on('navigate', () => {
        if (location.pathname !== path) {
            path = location.pathname;
            setTimeout(() => lost() && content());
        }
    });
}
