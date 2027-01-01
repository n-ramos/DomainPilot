import { daysUntil } from '@/lib/format';
import type { DomainCard, Protection, Tone } from '@/types';

/** État à montrer en premier : l'incident prime sur le cycle de vie. */
export function cardStatus(card: DomainCard): { label: string; tone: Tone } {
    if (card.archived) {
        return { label: 'Archivé', tone: 'off' };
    }

    if (card.health === 'down') {
        return { label: 'Hors ligne', tone: 'danger' };
    }

    if (card.incidents) {
        return { label: 'À vérifier', tone: 'warn' };
    }

    if (card.state === 'reserved') {
        return { label: 'Réservé', tone: 'off' };
    }

    return card.state === 'pending'
        ? { label: 'En attente', tone: 'info' }
        : { label: 'Actif', tone: 'ok' };
}

export function expiry(value: string | null): { label: string; soon: boolean } {
    if (!value) {
        return { label: '—', soon: false };
    }

    const days = daysUntil(value);

    return {
        label:
            days < 0
                ? 'Expiré'
                : days === 0
                  ? 'Aujourd’hui'
                  : `${days} jour${days > 1 ? 's' : ''}`,
        soon: days <= 60,
    };
}

export const domainTab = (id: number, tab: string): string =>
    `/domaines/${id}?onglet=${tab}`;

/** Cloudflare en clair : héberger la zone ne protège rien tant que le trafic ne passe pas par le proxy. */
export function protection(p: Protection): {
    label: string;
    tone: Tone;
    hint: string;
} {
    switch (p.level) {
        case 'protected':
            return {
                label: 'Protégé',
                tone: 'ok',
                hint: 'Tous les sites passent par Cloudflare',
            };
        case 'partial':
            return {
                label: `Partiel, ${p.proxied} sur ${p.sites}`,
                tone: 'warn',
                hint: `${p.proxied} sites sur ${p.sites} passent par Cloudflare`,
            };
        case 'dns':
            return {
                label: 'DNS seulement',
                tone: 'warn',
                hint: 'Zone chez Cloudflare, trafic direct vers le serveur',
            };
        case 'pending':
            return {
                label: 'En attente',
                tone: 'info',
                hint: 'Zone créée, serveurs de noms pas encore basculés',
            };
        case 'unknown':
            return {
                label: 'Lecture en cours',
                tone: 'info',
                hint: 'Zone Cloudflare pas encore lue',
            };
        case 'idle':
            return {
                label: 'Aucun site',
                tone: 'off',
                hint: 'Zone chez Cloudflare, aucun site relié',
            };
        case 'elsewhere':
            return {
                label: 'Autre compte',
                tone: 'info',
                hint: 'Zone dans un compte Cloudflare non connecté',
            };
        default:
            return {
                label: 'Sans Cloudflare',
                tone: 'off',
                hint: 'DNS hors de Cloudflare',
            };
    }
}
