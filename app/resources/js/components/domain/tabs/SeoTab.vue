<script setup lang="ts">
import { Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { ChartNoAxesCombined, RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';
import SearchMetrics from '@/components/domain/SearchMetrics.vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import LineChart from '@/components/LineChart.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Segmented from '@/components/Segmented.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ago, date, number } from '@/lib/format';
import { refresh, sitemap } from '@/routes/search';
import { edit } from '@/routes/wizard';
import type { DomainPage, SearchRow } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();

const days = ref<7 | 30 | 90>(30);
const state = computed(() => props.states.search_console);
const stats = computed(() => props.seo?.[days.value]);
const eligible = computed(
    () =>
        props.domain.environment === 'production' &&
        !['api', 'private', 'staging', 'reserved'].includes(
            props.domain.profile,
        ),
);
const form = useForm({
    sitemap:
        (state.value?.data?.sitemap as string) ??
        `https://${props.domain.fqdn}/sitemap.xml`,
});
const { start, stop } = usePoll(4000, { only: ['seo'] }, { autoStart: false });
const waiting = ref(false);

function load() {
    router.post(
        refresh(props.domain.id).url,
        { days: days.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                waiting.value = true;
                start();
                setTimeout(() => {
                    stop();
                    waiting.value = false;
                }, 20_000);
            },
        },
    );
}

const lists = computed<{ title: string; rows: SearchRow[] }[]>(() =>
    stats.value
        ? [
              { title: 'Requêtes', rows: stats.value.data.queries },
              { title: 'Pages', rows: stats.value.data.pages },
          ]
        : [],
);
const label = (key: string) =>
    key.replace(`https://${props.domain.fqdn}`, '') || '/';
</script>

<template>
    <Panel v-if="!eligible">
        <EmptyState
            :icon="ChartNoAxesCombined"
            title="Jamais proposé à Google"
            text="Un staging, une API, une application privée ou un domaine réservé n’a rien à faire dans les résultats de recherche. Change le type de projet si ce domaine sert un site public."
        />
    </Panel>
    <Panel v-else-if="!state">
        <EmptyState
            :icon="ChartNoAxesCombined"
            title="Search Console n’est pas activée"
            text="DomainPilot crée la propriété, pose l’entrée DNS de vérification et peut soumettre le sitemap."
        >
            <Button v-if="can.own" as-child variant="outline"
                ><Link :href="edit(domain.id)"
                    >Activer Search Console</Link
                ></Button
            >
        </EmptyState>
    </Panel>
    <template v-else>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3">
                <Segmented
                    v-model="days"
                    label="Période"
                    :options="[
                        { value: 7, label: '7 jours' },
                        { value: 30, label: '30 jours' },
                        { value: 90, label: '90 jours' },
                    ]"
                />
                <p v-if="stats" class="text-xs text-muted-foreground">
                    Du {{ date(stats.data.from) }} au {{ date(stats.data.to) }},
                    relevé {{ ago(stats.fetched_at) }}
                </p>
            </div>
            <div class="flex items-center gap-2">
                <StatusTag :value="state.state" />
                <Button
                    v-if="can.edit && state.state === 'active'"
                    variant="outline"
                    :disabled="waiting"
                    @click="load"
                    ><RefreshCw
                        :class="{ 'animate-spin': waiting }"
                    />Actualiser</Button
                >
            </div>
        </div>
        <Notice
            v-if="state.message"
            :tone="state.state === 'error' ? 'danger' : 'info'"
            >{{ state.message }}</Notice
        >
        <template v-if="stats">
            <SearchMetrics
                :current="stats.data.current"
                :previous="stats.data.previous"
            />
            <Panel v-if="stats.data.series.length">
                <LineChart
                    title="Clics par jour"
                    :points="
                        stats.data.series.map((s) => ({
                            label: date(s.keys[0]).replace(/ \d{4}$/, ''),
                            value: s.clicks,
                        }))
                    "
                    :format="(v) => number(v)"
                />
            </Panel>
            <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
                <Panel v-for="l in lists" :key="l.title" :title="l.title" flush>
                    <div class="min-w-0 overflow-x-auto">
                        <table class="w-full text-[13px]">
                            <thead>
                                <tr
                                    class="border-y bg-muted text-xs text-muted-foreground"
                                >
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-left font-medium sm:px-5"
                                    >
                                        {{
                                            l.title === 'Pages'
                                                ? 'Adresse'
                                                : 'Requête'
                                        }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        Clics
                                    </th>
                                    <th
                                        scope="col"
                                        class="hidden px-3 py-2 text-right font-medium sm:table-cell"
                                    >
                                        Impressions
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-right font-medium sm:px-5"
                                    >
                                        Position
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y tabular-nums">
                                <tr v-for="r in l.rows" :key="r.keys[0]">
                                    <td
                                        class="px-4 py-2.5 font-medium [overflow-wrap:anywhere] sm:px-5"
                                    >
                                        {{ label(r.keys[0]) }}
                                    </td>
                                    <td class="px-3 text-right">
                                        {{ number(r.clicks) }}
                                    </td>
                                    <td
                                        class="hidden px-3 text-right sm:table-cell"
                                    >
                                        {{ number(r.impressions) }}
                                    </td>
                                    <td class="px-4 text-right sm:px-5">
                                        {{ number(r.position ?? 0, 1) }}
                                    </td>
                                </tr>
                                <tr v-if="!l.rows.length">
                                    <td
                                        colspan="4"
                                        class="px-5 py-6 text-center text-muted-foreground"
                                    >
                                        Rien sur cette période.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Panel>
            </div>
        </template>
        <Panel v-else-if="state.state === 'active'">
            <EmptyState
                :icon="ChartNoAxesCombined"
                title="Pas encore de statistiques"
                text="Google publie ses données avec deux à trois jours de retard. Demande un premier relevé pour cette période."
            >
                <Button
                    v-if="can.edit"
                    variant="outline"
                    :disabled="waiting"
                    @click="load"
                    >Demander le relevé</Button
                >
            </EmptyState>
        </Panel>
        <Panel
            v-if="can.own && state.state === 'active'"
            title="Sitemap"
            :text="
                state.data?.sitemap
                    ? `Soumis : ${state.data.sitemap}`
                    : 'Aucun sitemap soumis pour l’instant.'
            "
        >
            <form
                class="flex flex-wrap items-end gap-3"
                @submit.prevent="
                    form.submit(sitemap(domain.id), { preserveScroll: true })
                "
            >
                <Field
                    v-slot="f"
                    label="Adresse du sitemap"
                    class="min-w-0 flex-1 basis-64"
                    :error="form.errors.sitemap"
                >
                    <Input
                        v-bind="f"
                        v-model="form.sitemap"
                        type="url"
                        required
                    />
                </Field>
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="form.processing"
                    >Soumettre à Google</Button
                >
            </form>
        </Panel>
    </template>
</template>
