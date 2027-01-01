import { ref, shallowRef } from 'vue';
import { notifyError } from '@/lib/flash';
import { errorMessage, json } from '@/lib/http';
import { confirmation } from '@/routes/password';

export type ConfirmRequest = {
    title: string;
    text: string;
    action: string;
    destructive?: boolean;
    /** Nom à recopier avant de pouvoir confirmer. */
    typed?: string;
};

export const confirmRequest = shallowRef<ConfirmRequest | null>(null);
export const identityOpen = ref(false);

let settleConfirm: ((ok: boolean) => void) | null = null;
let settleIdentity: ((ok: boolean) => void) | null = null;

/** Demande une confirmation explicite. `false` si la fenêtre est fermée. */
export function confirm(request: ConfirmRequest): Promise<boolean> {
    settleConfirm?.(false);
    confirmRequest.value = request;

    return new Promise((resolve) => (settleConfirm = resolve));
}

export function answerConfirm(ok: boolean): void {
    confirmRequest.value = null;
    settleConfirm?.(ok);
    settleConfirm = null;
}

/**
 * Le serveur exige une identité confirmée depuis moins de 15 minutes. On la demande avant
 * d'envoyer, sinon la redirection ferait perdre la saisie.
 */
export async function confirmIdentity(): Promise<boolean> {
    const { confirmed } = await json<{ confirmed: boolean }>(
        confirmation({ query: { seconds: 840 } }),
    );

    if (confirmed) {
        return true;
    }

    identityOpen.value = true;

    return new Promise((resolve) => (settleIdentity = resolve));
}

export function answerIdentity(ok: boolean): void {
    identityOpen.value = false;
    settleIdentity?.(ok);
    settleIdentity = null;
}

/** Exécute une action sensible une fois l'identité confirmée. */
export async function secure(run: () => unknown): Promise<void> {
    let confirmed: boolean;

    try {
        confirmed = await confirmIdentity();
    } catch (e) {
        notifyError(errorMessage(e));

        return;
    }

    if (confirmed) {
        await run();
    }
}
