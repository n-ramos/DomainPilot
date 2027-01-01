<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronRight, Mail, Send } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { domainTab } from '@/lib/domain';
import { ago, dateTime, number, plural } from '@/lib/format';
import { index as connections } from '@/routes/connections';
import { edit } from '@/routes/wizard';
import type { MailMessage } from '@/types';

const props = defineProps<{
    connection: {
        status: string;
        can_manage: boolean;
        error: string | null;
        synced_at: string | null;
        domains: number;
    } | null;
    webhook: boolean;
    limits: {
        domains: number | null;
        daily: number | null;
        monthly: number | null;
    };
    /** Relevé de tout le compte Resend, absent si Resend ne l'a pas communiqué. */
    plan: {
        free: boolean | null;
        today: number | null;
        month: number | null;
    } | null;
    usage: { today: number; month: number } | null;
    domains: {
        id: number;
        domain_id: number;
        fqdn: string;
        status: string;
        from: string | null;
        key: boolean;
        checked_at: string | null;
        dmarc: string | null;
    }[];
    elsewhere: string[];
    without: { id: number; unicode: string }[];
    messages: MailMessage[];
}>();
const owner = computed(() => usePage().props.auth.user.owner);
const meters = computed(() =>
    props.usage && props.connection
        ? [
              {
                  label: 'Domaines chez Resend',
                  value: props.connection.domains,
                  max: props.limits.domains,
              },
              {
                  label: 'Envois du jour',
                  value: props.plan?.today ?? props.usage.today,
                  max: props.limits.daily,
              },
              {
                  label: 'Envois du mois',
                  value: props.plan?.month ?? props.usage.month,
                  max: props.limits.monthly,
              },
          ]
        : [],
);
const quotaText = computed(() => {
    const offer =
        props.plan?.free === true
            ? 'Offre gratuite. '
            : props.plan?.free === false
              ? 'Offre payante : le détail de tes limites est sur la page Usage de Resend. '
              : '';

    if (props.plan?.month == null) {
        return `${offer}Les envois comptés sont ceux de DomainPilot, pas ceux de tes applications.`;
    }

    return props.plan.today == null
        ? `${offer}Le mois compte tout ton compte Resend, le jour seulement DomainPilot.`
        : `${offer}Les envois comptés sont ceux de tout ton compte Resend.`;
});
</script>

<template>
    <PageHeader
        title="Messagerie"
        text="Envois transactionnels par Resend, pour les domaines que tu choisis."
    />

    <Notice
        v-if="owner && !connection"
        tone="warn"
        title="Resend n’est pas connecté"
    >
        Renseigne la clé d’administration dans l’environnement du serveur, puis
        <Link
            :href="connections()"
            class="font-semibold underline underline-offset-4"
            >ajoute la connexion</Link
        >. Tes domaines fonctionnent sans elle.
    </Notice>
    <Notice v-else-if="connection?.error" tone="danger">{{
        connection.error
    }}</Notice>
    <Notice v-else-if="connection && !connection.can_manage" tone="warn"
        >La clé Resend du serveur est limitée à l’envoi. La gestion des domaines
        demande une clé avec accès complet.</Notice
    >

    <Panel v-if="meters.length" title="Quotas" :text="quotaText">
        <template #actions><StatusTag :value="connection!.status" /></template>
        <dl class="grid grid-cols-1 gap-5 sm:grid-cols-3">
            <div v-for="m in meters" :key="m.label">
                <dt class="text-xs text-muted-foreground">{{ m.label }}</dt>
                <dd class="mt-1 font-semibold tabular-nums">
                    {{ number(m.value)
                    }}<template v-if="m.max"> sur {{ number(m.max) }}</template>
                </dd>
                <dd
                    v-if="m.max"
                    class="mt-2 h-1.5 overflow-hidden rounded-full bg-muted"
                    aria-hidden="true"
                >
                    <span
                        class="block h-full rounded-full"
                        :class="
                            m.value >= m.max * 0.8
                                ? 'bg-degraded'
                                : 'bg-primary'
                        "
                        :style="{
                            width: `${Math.min(100, (100 * m.value) / m.max)}%`,
                        }"
                    />
                </dd>
            </div>
        </dl>
        <p v-if="!webhook" class="mt-5 text-xs text-muted-foreground">
            Webhook non configuré : la livraison, les rebonds et les plaintes ne
            remontent pas. Ajoute RESEND_WEBHOOK_SECRET sur le serveur.
        </p>
    </Panel>

    <Panel title="Domaines d’envoi" flush>
        <ul v-if="domains.length" class="divide-y border-t">
            <li v-for="m in domains" :key="m.id">
                <Link
                    :href="domainTab(m.domain_id, 'messagerie')"
                    class="flex items-center gap-4 px-4 py-3.5 outline-none hover:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5"
                >
                    <span class="min-w-0 flex-1">
                        <b
                            class="block font-semibold [overflow-wrap:anywhere]"
                            >{{ m.fqdn }}</b
                        >
                        <span
                            class="text-xs [overflow-wrap:anywhere] text-muted-foreground"
                            >{{ m.from ?? 'Expéditeur à choisir' }}, relu
                            {{ ago(m.checked_at)
                            }}{{ m.key ? '' : ', sans clé d’envoi' }}</span
                        >
                    </span>
                    <StatusTag
                        class="max-sm:hidden"
                        :value="m.dmarc ?? 'unknown'"
                        :label="
                            m.dmarc === 'active'
                                ? 'DMARC présent'
                                : 'DMARC à vérifier'
                        "
                    />
                    <StatusTag :value="m.status" />
                    <ChevronRight class="size-4 text-muted-foreground" />
                </Link>
            </li>
        </ul>
        <EmptyState
            v-else
            :icon="Mail"
            title="Aucun domaine d’envoi"
            text="L’envoi s’active domaine par domaine. La réception déjà en place n’est jamais modifiée."
            class="border-t"
        />
        <p
            v-if="elsewhere.length"
            class="border-t px-4 py-3.5 text-xs leading-relaxed [overflow-wrap:anywhere] text-muted-foreground sm:px-5"
        >
            Aussi chez Resend, sans domaine correspondant dans DomainPilot :
            {{ elsewhere.join(', ') }}.
        </p>
    </Panel>

    <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
        <Panel title="Derniers envois">
            <Row
                v-for="m in messages"
                :key="m.id"
                :title="m.recipient"
                :text="`${m.kind === 'test' ? 'Test' : 'Alerte'}, ${dateTime(m.created_at)}${m.error ? `. ${m.error}` : ''}`"
                ><StatusTag :value="m.status"
            /></Row>
            <p
                v-if="!messages.length"
                class="flex items-center gap-2.5 text-[13px] text-muted-foreground"
            >
                <Send class="size-4" />Aucun email envoyé par DomainPilot.
            </p>
        </Panel>
        <Panel
            v-if="owner && without.length"
            :title="
                plural(
                    without.length,
                    'domaine sans envoi',
                    'domaines sans envoi',
                )
            "
        >
            <ul class="max-h-80 divide-y overflow-y-auto">
                <li
                    v-for="d in without"
                    :key="d.id"
                    class="flex items-center justify-between gap-3 py-2.5 first:pt-0"
                >
                    <span class="min-w-0 [overflow-wrap:anywhere]">{{
                        d.unicode
                    }}</span>
                    <Button
                        v-if="connection?.can_manage"
                        as-child
                        variant="outline"
                        size="sm"
                        ><Link
                            :href="edit(d.id)"
                            :aria-label="`Activer l’envoi pour ${d.unicode}`"
                            >Activer</Link
                        ></Button
                    >
                </li>
            </ul>
        </Panel>
    </div>
</template>
