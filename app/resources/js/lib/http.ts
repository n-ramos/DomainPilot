/** Appels JSON hors navigation : aperçu de zone, devis, lecture en direct. */
export class HttpError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string> = {},
    ) {
        super(message);
    }
}

function token(): string {
    const value = document.cookie
        .split('; ')
        .find((c) => c.startsWith('XSRF-TOKEN='))
        ?.slice(11);

    return value ? decodeURIComponent(value) : '';
}

export async function json<T>(
    route: { url: string; method: string },
    body?: unknown,
): Promise<T> {
    let response: Response;

    try {
        response = await fetch(route.url, {
            method: route.method.toUpperCase(),
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': token(),
                ...(body === undefined
                    ? {}
                    : { 'Content-Type': 'application/json' }),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch {
        throw new HttpError(
            'Le serveur ne répond pas. Vérifie ta connexion, puis réessaie.',
            0,
        );
    }

    const data = (await response.json().catch(() => ({}))) as {
        message?: string;
        errors?: Record<string, string[]>;
    };

    if (!response.ok) {
        const errors = Object.fromEntries(
            Object.entries(data.errors ?? {}).map(([k, v]) => [k, v[0]]),
        );
        const fallback =
            response.status === 419
                ? 'La session a expiré. Recharge la page.'
                : response.status === 429
                  ? 'Trop de demandes en peu de temps. Attends une minute.'
                  : 'La demande a échoué. Réessaie dans un instant.';

        throw new HttpError(
            Object.values(errors)[0] ??
                (response.status < 500 &&
                response.status !== 419 &&
                response.status !== 429
                    ? data.message
                    : undefined) ??
                fallback,
            response.status,
            errors,
        );
    }

    return data as T;
}

export const errorMessage = (e: unknown): string =>
    e instanceof Error ? e.message : 'La demande a échoué. Réessaie.';
