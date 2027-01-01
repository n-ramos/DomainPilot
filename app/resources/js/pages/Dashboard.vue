<script setup lang="ts">
import { Link, usePage, usePoll } from '@inertiajs/vue3';
import {
    Activity,
    ArrowRight,
    CircleCheck,
    Globe,
    Plus,
    Search,
    Send,
    TriangleAlert,
} from '@lucide/vue';
import { computed } from 'vue';
import DomainList from '@/components/domain/DomainList.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import SearchInput from '@/components/SearchInput.vue';
import SelectBox from '@/components/SelectBox.vue';
import Sparkline from '@/components/Sparkline.vue';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/composables/useFilters';
import { ago, money, number, percent, plural } from '@/lib/format';
import { index as connections } from '@/routes/connections';
import { index as domainsIndex } from '@/routes/domains';
import { index as journal } from '@/routes/journal';
import { create } from '@/routes/wizard';
import type { ActivityRow, DomainCard } from '@/types';

const props = defineProps<{
    metrics: {
        domains: {
            total: number;
            active: number;
            pending: number;
            reserved: number;
            expiring: number;
        };
        uptime: { value: number | null; hosts: number; series: number[] };
        mail: {
            connected: boolean;
            month: number;
            today: number;
        } | null;
        incidents: number;
        actions: number;
        costs: Record<string, number>;
        costs_unknown: number;
    };
    domains: DomainCard[];
    filters: { q?: string; statut?: string };
    alerts: {
        tone: 'error' | 'warning';
        title: string;
        at: string | null;
        href: string;
    }[];
    activity: ActivityRow[];
}>();

usePoll(60_000);
const user = computed(() => usePage().props.auth.user);
const { filters, reset } = useFilters(['q', 'statut'] as const, props.filters, [
    'domains',
    'filters',
]);
const m = computed(() => props.metrics);
const costs = computed(
    () =>
        Object.entries(m.value.costs)
            .map(([currency, total]) => money(total, currency))
            .join(' + ') || null,
);
const cards = computed(() => [
    {
        label: 'Domaines',
        icon: Globe,
        value: number(m.value.domains.total),
        text: [
            plural(m.value.domains.active, 'actif'),
            m.value.domains.pending
                ? `${m.value.domains.pending} en attente`
                : '',
            m.value.domains.expiring
                ? `${m.value.domains.expiring} à renouveler sous 60 jours`
                : '',
        ]
            .filter(Boolean)
            .join(', '),
    },
    {
        label: 'Disponibilité',
        icon: Activity,
        value: percent(m.value.uptime.value),
        text: m.value.uptime.hosts
            ? `Sur 30 jours, ${plural(m.value.uptime.hosts, 'site suivi', 'sites suivis')}`
            : 'Aucun site surveillé',
        series: m.value.uptime.series,
    },
    m.value.mail?.connected
        ? {
              label: 'Mails envoyés',
              icon: Send,
              value: number(m.value.mail.month),
              text: `Par DomainPilot ce mois-ci, ${m.value.mail.today} aujourd’hui`,
          }
        : {
              label: 'Mails envoyés',
              icon: Send,
              value: '—',
              text: 'Resend n’est pas connecté',
          },
    {
        label: 'À surveiller',
        icon: TriangleAlert,
        value: number(m.value.incidents + m.value.actions),
        text:
            m.value.incidents + m.value.actions
                ? [
                      m.value.incidents
                          ? plural(m.value.incidents, 'incident')
                          : '',
                      m.value.actions
                          ? plural(
                                m.value.actions,
                                'action requise',
                                'actions requises',
                            )
                          : '',
                  ]
                      .filter(Boolean)
                      .join(', ')
                : 'Rien ne demande ton attention',
        alert: m.value.incidents + m.value.actions > 0,
    },
]);
const STATUSES = [
    { value: '', label: 'Tous les statuts' },
    { value: 'active', label: 'Actifs' },
    { value: 'incident', label: 'À vérifier' },
    { value: 'pending', label: 'En attente' },
    { value: 'reserved', label: 'Réservés' },
    { value: 'expiring', label: 'Expirent bientôt' },
];
</script>

<template>
    <PageHeader
        title="Vue d’ensemble"
        text="Tes domaines et tes services en un coup d’œil."
    >
        <Button v-if="user.owner" as-child>
            <Link :href="create()"><Plus />Ajouter un domaine</Link>
        </Button>
    </PageHeader>

    <section aria-label="Chiffres clés">
        <dl class="grid grid-cols-2 gap-2.5 sm:gap-4 xl:grid-cols-4">
            <div
                v-for="c in cards"
                :key="c.label"
                class="relative min-w-0 panel p-3.5 sm:p-5"
            >
                <dt
                    class="flex items-center justify-between gap-2 text-xs font-semibold sm:text-sm"
                >
                    <a
                        v-if="c.alert && alerts.length"
                        href="#a-surveiller"
                        class="rounded-sm outline-none after:absolute after:inset-0 after:rounded-xl hover:underline focus-visible:after:ring-2 focus-visible:after:ring-ring"
                        >{{ c.label }}</a
                    ><template v-else>{{ c.label }}</template><component
                        :is="c.icon"
                        class="hidden size-4.5 sm:block"
                        :class="c.alert ? 'text-warn' : ''"
                        stroke-width="1.75"
                    />
                </dt>
                <dd
                    class="mt-3 mb-1.5 text-[27px] leading-none font-[650] tracking-[-0.03em] whitespace-nowrap tabular-nums"
                >
                    {{ c.value }}
                </dd>
                <dd
                    class="text-[11px] leading-snug text-muted-foreground max-sm:text-[12px]"
                    :class="c.series ? 'sm:pr-[38%]' : ''"
                >
                    {{ c.text }}
                </dd>
                <Sparkline
                    v-if="c.series"
                    :values="c.series"
                    class="absolute right-3.5 bottom-4 hidden w-[34%] sm:block"
                />
            </div>
        </dl>
        <p
            v-if="m.domains.total"
            class="mt-3 text-[13px] text-muted-foreground"
        >
            <template v-if="costs"
                >Renouvellements :
                <b class="font-semibold whitespace-nowrap text-foreground">{{
                    costs
                }}</b>
                par an</template
            ><template v-if="m.costs_unknown"
                >{{ costs ? ', sans compter ' : ''
                }}{{
                    plural(
                        m.costs_unknown,
                        'domaine sans prix renseigné',
                        'domaines sans prix renseigné',
                    )
                }}</template
            >.
        </p>
    </section>

    <Panel
        v-if="alerts.length"
        id="a-surveiller"
        title="À surveiller"
        class="scroll-mt-4"
    >
        <ul class="divide-y">
            <li
                v-for="a in alerts"
                :key="a.href + a.title"
                class="flex items-center justify-between gap-4 py-3.5 first:pt-0 last:pb-0"
            >
                <div class="min-w-0">
                    <p
                        class="font-medium [overflow-wrap:anywhere]"
                        :class="a.tone === 'error' ? 'text-danger' : ''"
                    >
                        {{ a.title }}
                    </p>
                    <p v-if="a.at" class="text-xs text-muted-foreground">
                        {{ ago(a.at) }}
                    </p>
                </div>
                <Button as-child variant="outline" size="sm"
                    ><Link :href="a.href">Vérifier</Link></Button
                >
            </li>
        </ul>
    </Panel>

    <DomainList title="Mes domaines" :domains="domains">
        <template v-if="m.domains.total" #filters>
            <SearchInput
                v-model="filters.q"
                label="Rechercher un domaine"
                placeholder="Rechercher un domaine…"
                class="max-sm:w-full sm:w-56"
            />
            <SelectBox
                v-model="filters.statut"
                aria-label="Filtrer par statut"
                class="max-sm:w-full sm:w-44"
                :options="STATUSES"
            />
        </template>
        <template #empty>
            <EmptyState
                v-if="m.domains.total"
                :icon="Search"
                title="Aucun domaine ne correspond"
                text="Essaie un autre nom ou retire le filtre de statut."
                class="border-t"
            >
                <Button variant="outline" @click="reset"
                    >Effacer les filtres</Button
                >
            </EmptyState>
            <EmptyState
                v-else
                :icon="Globe"
                title="Aucun domaine pour l’instant"
                :text="
                    user.owner
                        ? 'Connecte ton registrar ou Cloudflare pour importer tes domaines, ou ajoute le premier à la main.'
                        : 'Aucun projet ne t’a encore été partagé. Demande au propriétaire de l’espace.'
                "
                class="border-t"
            >
                <Button v-if="user.owner" as-child variant="outline"
                    ><Link :href="connections()"
                        >Connecter un fournisseur</Link
                    ></Button
                >
            </EmptyState>
        </template>
        <template
            v-if="domains.length < m.domains.total && domains.length >= 24"
            #footer
        >
            <div class="border-t p-3 text-center">
                <Button as-child variant="ghost"
                    ><Link :href="domainsIndex()"
                        >Voir les {{ m.domains.total }} domaines<ArrowRight
                    /></Link>
                </Button>
            </div>
        </template>
    </DomainList>

    <div
        v-if="m.domains.total"
        class="grid grid-cols-1 gap-4"
        :class="alerts.length ? '' : 'xl:grid-cols-2'"
    >
        <Panel v-if="!alerts.length" title="À surveiller">
            <p
                class="flex items-center gap-2.5 text-[13px] text-muted-foreground"
            >
                <CircleCheck class="size-4.5 text-brand" />Aucune alerte.
            </p>
        </Panel>
        <Panel title="Activité récente">
            <template #actions>
                <Button as-child variant="ghost" size="sm" class="-my-1"
                    ><Link :href="journal()">Tout le journal</Link></Button
                >
            </template>
            <ul class="divide-y">
                <li
                    v-for="a in activity"
                    :key="a.id"
                    class="flex items-baseline justify-between gap-4 py-3 first:pt-0 last:pb-0"
                >
                    <span
                        class="min-w-0 text-[13px] [overflow-wrap:anywhere]"
                        >{{ a.summary }}</span
                    >
                    <span
                        class="shrink-0 text-xs whitespace-nowrap text-muted-foreground"
                        >{{ ago(a.at) }}</span
                    >
                </li>
            </ul>
        </Panel>
    </div>
</template>
