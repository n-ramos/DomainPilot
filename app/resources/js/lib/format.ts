import { usePage } from '@inertiajs/vue3';
import type { Tone } from '@/types';

const NONE = '—';
const zone = () => usePage().props.timezone;

/** Les dates sans décalage viennent de la base, en UTC. */
export function parse(value: string): Date {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return new Date(`${value}T12:00:00Z`);
    }

    return new Date(
        /(Z|[+-]\d{2}:?\d{2})$/.test(value)
            ? value
            : `${value.replace(' ', 'T')}Z`,
    );
}

export function date(value: string | null | undefined): string {
    return value
        ? new Intl.DateTimeFormat('fr-FR', {
              dateStyle: 'medium',
              timeZone: zone(),
          }).format(parse(value))
        : NONE;
}

export function dateTime(value: string | null | undefined): string {
    return value
        ? new Intl.DateTimeFormat('fr-FR', {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
              timeZone: zone(),
          }).format(parse(value))
        : NONE;
}

export function ago(value: string | null | undefined): string {
    if (!value) {
        return 'jamais';
    }

    const seconds = (parse(value).getTime() - Date.now()) / 1000;
    const units: [Intl.RelativeTimeFormatUnit, number][] = [
        ['day', 86400],
        ['hour', 3600],
        ['minute', 60],
    ];

    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) {
            return new Intl.RelativeTimeFormat('fr-FR', {
                numeric: 'auto',
            }).format(Math.round(seconds / size), unit);
        }
    }

    return 'à l’instant';
}

export const daysUntil = (value: string): number =>
    Math.ceil((parse(value).getTime() - Date.now()) / 86400000);

export function duration(from: string, to: string | null): string {
    const minutes = Math.max(
        1,
        Math.round(
            ((to ? parse(to).getTime() : Date.now()) - parse(from).getTime()) /
                60000,
        ),
    );

    if (minutes < 60) {
        return `${minutes} min`;
    }

    return minutes < 2880
        ? `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`
        : `${Math.round(minutes / 1440)} jours`;
}

export function money(
    value: string | number | null | undefined,
    currency = 'EUR',
): string {
    return value === null || value === undefined || value === ''
        ? NONE
        : new Intl.NumberFormat('fr-FR', {
              style: 'currency',
              currency,
          }).format(Number(value));
}

export const number = (value: number, digits = 0): string =>
    new Intl.NumberFormat('fr-FR', {
        maximumFractionDigits: digits,
    }).format(value);

export const percent = (value: number | null | undefined): string =>
    value === null || value === undefined ? NONE : `${number(value, 2)} %`;

/** Unités décimales, comme les factures des fournisseurs. */
export function bytes(value: number): string {
    const i = value ? Math.min(Math.floor(Math.log10(value) / 3), 4) : 0;

    return `${number(value / 1000 ** i, i ? 1 : 0)} ${['o', 'Ko', 'Mo', 'Go', 'To'][i]}`;
}

export const plural = (
    n: number,
    one: string,
    many: string = `${one}s`,
): string => `${number(n)} ${n > 1 ? many : one}`;

export const ENVIRONMENTS: Record<string, string> = {
    production: 'Production',
    staging: 'Staging',
    development: 'Développement',
};

export const SERVICES: Record<string, { label: string; hint: string }> = {
    cloudflare: {
        label: 'Zone Cloudflare',
        hint: 'Zone DNS, délégation et proxy. Offre gratuite.',
    },
    https_strict: {
        label: 'HTTPS strict',
        hint: 'Appliqué une fois un certificat valide trouvé à l’origine.',
    },
    waf: {
        label: 'WAF et anti-bot',
        hint: 'Fait passer tes sites par Cloudflare et bloque l’accès aux fichiers sensibles.',
    },
    dnssec: {
        label: 'DNSSEC',
        hint: 'Chaîne de confiance vérifiée chez le registrar.',
    },
    turnstile: {
        label: 'Turnstile',
        hint: 'Widget créé ici, validation à intégrer dans ton application.',
    },
    search_console: {
        label: 'Search Console',
        hint: 'Propriété Google vérifiée par DNS, sitemap facultatif.',
    },
    monitoring: {
        label: 'Surveillance',
        hint: 'Disponibilité, latence, certificat et DNS.',
    },
    alerts: {
        label: 'Alertes',
        hint: 'Notification à l’incident et au rétablissement.',
    },
    preview: {
        label: 'Aperçus',
        hint: 'Capture du site chaque jour, ordinateur et mobile.',
    },
};

const STATES: Record<string, [string, Tone]> = {
    active: ['Actif', 'ok'],
    connected: ['Connecté', 'ok'],
    verified: ['Vérifié', 'ok'],
    succeeded: ['Terminé', 'ok'],
    success: ['Réussi', 'ok'],
    done: ['Réussi', 'ok'],
    delivered: ['Livré', 'ok'],
    up: ['En ligne', 'ok'],
    running: ['En cours', 'info'],
    queued: ['En file', 'info'],
    waiting: ['En attente', 'info'],
    pending: ['En attente', 'info'],
    sending: ['Envoi en cours', 'info'],
    sent: ['Accepté', 'info'],
    accepted: ['Accepté', 'info'],
    delivery_delayed: ['Livraison retardée', 'warn'],
    not_started: ['À vérifier', 'warn'],
    temporary_failure: ['À revérifier', 'warn'],
    partially_verified: ['En partie vérifié', 'warn'],
    partially_failed: ['En partie en échec', 'warn'],
    action_required: ['Action requise', 'warn'],
    warning: ['À vérifier', 'warn'],
    unknown: ['Non vérifié', 'off'],
    unsupported: ['Non disponible', 'off'],
    error: ['Erreur', 'danger'],
    failed: ['Échec', 'danger'],
    failure: ['Échec', 'danger'],
    bounced: ['Rejeté', 'danger'],
    complained: ['Signalé indésirable', 'danger'],
    suppressed: ['Bloqué', 'danger'],
    down: ['Hors ligne', 'danger'],
    disconnected: ['Déconnecté', 'off'],
    disabled: ['Inactif', 'off'],
    reserved: ['Réservé', 'off'],
    local: ['Suivi local', 'off'],
    archived: ['Archivé', 'off'],
    cancelled: ['Arrêté', 'off'],
    canceled: ['Annulé', 'off'],
    skipped: ['Ignoré', 'off'],
    idle: ['Au repos', 'off'],
};

export function state(value: string | null | undefined): {
    label: string;
    tone: Tone;
} {
    const [label, tone] = STATES[value ?? ''] ?? ['Inactif', 'off'];

    return { label, tone };
}

/** Plateformes qui hébergent des applications : valeurs possibles de Host.target. */
export const PLATFORMS: Record<string, string> = {
    dokploy: 'Dokploy',
    coolify: 'Coolify',
};

export const ORIGINS: Record<string, string> = {
    ...PLATFORMS,
    manual: 'Manuel',
    resend: 'Resend',
    google: 'Google Search Console',
    search_console: 'Google Search Console',
    import: 'Import',
    cloudflare: 'Cloudflare',
    other: 'Autre',
};
