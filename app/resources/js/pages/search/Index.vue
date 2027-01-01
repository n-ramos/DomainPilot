<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChartNoAxesCombined, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { domainTab } from '@/lib/domain';
import { ago, number } from '@/lib/format';
import { index as connections } from '@/routes/connections';
import type { SearchTotals } from '@/types';

const props = defineProps<{
    connected: boolean;
    configured: boolean;
    domains: {
        id: number;
        unicode: string;
        state: string | null;
        message: string | null;
        eligible: boolean;
        current: SearchTotals | null;
        previous: SearchTotals | null;
        fetched_at: string | null;
    }[];
}>();
const owner = computed(() => usePage().props.auth.user.owner);
const followed = computed(() => props.domains.filter((d) => d.state));
const others = computed(() => props.domains.filter((d) => !d.state));
const trend = (now?: number | null, before?: number | null) =>
    !before || now === null || now === undefined
        ? null
        : `${now >= before ? '+' : '−'}${number(Math.abs(((now - before) / before) * 100))} %`;
</script>

<template>
    <PageHeader
        title="Search Console"
        text="Clics et positions des 30 derniers jours, pour tes sites publics."
    />
    <Notice
        v-if="owner && !connected"
        tone="warn"
        title="Google n’est pas connecté"
    >
        <template v-if="configured"
            ><Link
                :href="connections()"
                class="font-semibold underline underline-offset-4"
                >Autorise ton compte Google</Link
            >
            pour vérifier tes sites et lire leurs statistiques.</template
        >
        <template v-else
            >Les identifiants OAuth Google sont absents de l’environnement du
            serveur. Le guide des connecteurs explique comment les
            créer.</template
        >
    </Notice>
    <Panel title="Sites suivis" flush>
        <div v-if="followed.length" class="min-w-0 border-t">
            <ul class="divide-y">
                <li v-for="d in followed" :key="d.id">
                    <Link
                        :href="domainTab(d.id, 'seo')"
                        class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-6 gap-y-3 px-4 py-4 outline-none hover:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5 lg:grid-cols-[minmax(0,1fr)_110px_120px_90px_90px_20px]"
                    >
                        <span class="min-w-0">
                            <b
                                class="block font-semibold [overflow-wrap:anywhere]"
                                >{{ d.unicode }}</b
                            >
                            <span class="text-xs text-muted-foreground">{{
                                d.message ??
                                (d.fetched_at
                                    ? `Relevé ${ago(d.fetched_at)}`
                                    : 'Pas encore de relevé')
                            }}</span>
                        </span>
                        <StatusTag
                            :value="d.state"
                            class="justify-self-end lg:hidden"
                        />
                        <dl
                            v-if="d.current"
                            class="col-span-2 grid grid-cols-4 gap-3 lg:contents"
                        >
                            <div
                                v-for="[k, v, t] in [
                                    [
                                        'Clics',
                                        number(d.current.clicks),
                                        trend(
                                            d.current.clicks,
                                            d.previous?.clicks,
                                        ),
                                    ],
                                    [
                                        'Impressions',
                                        number(d.current.impressions),
                                        trend(
                                            d.current.impressions,
                                            d.previous?.impressions,
                                        ),
                                    ],
                                    [
                                        'CTR',
                                        d.current.ctr === null
                                            ? '—'
                                            : `${number(d.current.ctr * 100, 1)} %`,
                                        null,
                                    ],
                                    [
                                        'Position',
                                        d.current.position === null
                                            ? '—'
                                            : number(d.current.position, 1),
                                        null,
                                    ],
                                ]"
                                :key="k!"
                                class="min-w-0"
                            >
                                <dt
                                    class="truncate text-xs text-muted-foreground"
                                >
                                    {{ k }}
                                </dt>
                                <dd
                                    class="font-semibold whitespace-nowrap tabular-nums"
                                >
                                    {{ v }}
                                    <span
                                        v-if="t"
                                        class="text-[11px] font-normal text-muted-foreground max-sm:hidden max-sm:text-[12px]"
                                        >{{ t }}</span
                                    >
                                </dd>
                            </div>
                        </dl>
                        <span v-else class="hidden lg:col-span-4 lg:block"
                            ><StatusTag :value="d.state"
                        /></span>
                        <ChevronRight
                            class="hidden size-4 text-muted-foreground lg:block"
                        />
                    </Link>
                </li>
            </ul>
        </div>
        <EmptyState
            v-else
            :icon="ChartNoAxesCombined"
            title="Aucun site suivi"
            text="Active Search Console depuis la configuration d’un site public en production."
            class="border-t"
        />
    </Panel>
    <Panel v-if="others.length" title="Sans Search Console">
        <ul class="divide-y">
            <li
                v-for="d in others"
                :key="d.id"
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0"
            >
                <Link
                    :href="domainTab(d.id, 'seo')"
                    class="min-w-0 font-medium [overflow-wrap:anywhere] underline-offset-4 hover:underline"
                    >{{ d.unicode }}</Link
                >
                <span class="text-xs text-muted-foreground">{{
                    d.eligible
                        ? 'Site public, à activer si tu le souhaites'
                        : 'Jamais proposé à Google : staging, API, privé ou réservé'
                }}</span>
            </li>
        </ul>
    </Panel>
</template>
