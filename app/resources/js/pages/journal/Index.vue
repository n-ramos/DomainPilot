<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { History } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import FilterChips from '@/components/filters/FilterChips.vue';
import FilterSheet from '@/components/filters/FilterSheet.vue';
import type { FilterGroup } from '@/components/filters/types';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import SearchInput from '@/components/SearchInput.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/composables/useFilters';
import { dateTime, plural } from '@/lib/format';
import { show } from '@/routes/domains';
import { show as operation } from '@/routes/operations';
import type { OperationRow, Tone } from '@/types';

const props = defineProps<{
    entries: {
        data: {
            id: number;
            action: string;
            summary: string;
            level: 'info' | 'warning' | 'error';
            at: string;
            user: string | null;
            domain: { id: number; unicode: string } | null;
            before: unknown;
            after: unknown;
        }[];
        page: number;
        pages: number;
        total: number;
    };
    operations: OperationRow[];
    filters: Record<string, string>;
    domains: { id: number; unicode: string }[];
}>();
const KEYS = ['q', 'niveau', 'domaine'] as const;
const { filters, loading, reset } = useFilters(KEYS, props.filters, [
    'entries',
    'filters',
]);
const filtered = computed(() => KEYS.some((k) => filters[k] !== ''));
const groups = computed<FilterGroup[]>(() => [
    {
        key: 'niveau',
        label: 'Niveau',
        options: [
            { value: 'info', label: 'Information' },
            { value: 'warning', label: 'À noter' },
            { value: 'error', label: 'Erreur' },
        ],
    },
    {
        key: 'domaine',
        label: 'Domaine',
        options: props.domains.map((d) => ({
            value: String(d.id),
            label: d.unicode,
        })),
    },
]);
const set = (key: string, value: string) =>
    (filters[key as (typeof KEYS)[number]] = value);
const TONES: Record<string, { label: string; tone: Tone }> = {
    warning: { label: 'À noter', tone: 'warn' },
    error: { label: 'Erreur', tone: 'danger' },
};
const pretty = (v: unknown) => JSON.stringify(v, null, 2);
</script>

<template>
    <PageHeader
        title="Journal"
        text="Qui a changé quoi, et quand. Les secrets n’y figurent jamais."
    />
    <Panel v-if="operations.length" title="Opérations en cours">
        <Row
            v-for="o in operations"
            :key="o.id"
            :title="o.title"
            :text="dateTime(o.created_at)"
        >
            <StatusTag :value="o.status" />
            <Button as-child variant="outline" size="sm"
                ><Link :href="operation(o.id)">Suivre</Link></Button
            >
        </Row>
    </Panel>
    <Panel :title="plural(entries.total, 'événement')" flush>
        <template #actions>
            <SearchInput
                v-model="filters.q"
                label="Rechercher dans le journal"
                placeholder="Rechercher…"
                class="max-sm:w-full sm:w-52"
            />
            <FilterSheet
                :groups="groups"
                :filters="filters"
                :result="plural(entries.total, 'événement')"
                :loading="loading"
                @set="set"
            />
        </template>
        <FilterChips
            :groups="groups"
            :filters="filters"
            @remove="set($event, '')"
        />
        <ul v-if="entries.data.length" class="divide-y border-t">
            <li
                v-for="e in entries.data"
                :key="e.id"
                class="grid gap-x-4 gap-y-1 px-4 py-3.5 sm:grid-cols-[130px_minmax(0,1fr)] sm:px-5"
            >
                <time
                    class="text-xs whitespace-nowrap text-muted-foreground tabular-nums sm:pt-0.5"
                    :datetime="e.at"
                    >{{ dateTime(e.at) }}</time
                >
                <div class="min-w-0">
                    <p
                        class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[13px]"
                    >
                        <span class="font-medium [overflow-wrap:anywhere]">{{
                            e.summary
                        }}</span>
                        <StatusTag
                            v-if="TONES[e.level]"
                            v-bind="TONES[e.level]"
                        />
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        <Link
                            v-if="e.domain"
                            :href="show(e.domain.id)"
                            class="underline-offset-4 hover:underline"
                            >{{ e.domain.unicode }}</Link
                        ><template v-if="e.domain">, </template>{{
                            e.user ?? 'Automatique'
                        }}
                    </p>
                    <details v-if="e.before || e.after" class="mt-1.5">
                        <summary class="w-fit text-xs font-medium text-brand">
                            Détail avant et après
                        </summary>
                        <div class="mt-2 grid grid-cols-1 gap-2 md:grid-cols-2">
                            <div
                                v-for="[k, v] in [
                                    ['Avant', e.before],
                                    ['Après', e.after],
                                ].filter((x) => x[1])"
                                :key="String(k)"
                                class="min-w-0"
                            >
                                <p class="mb-1 text-xs text-muted-foreground">
                                    {{ k }}
                                </p>
                                <pre
                                    class="max-h-64 overflow-auto rounded-md bg-muted p-3 font-mono text-[11px] leading-relaxed max-sm:text-[12px]"
                                    >{{ pretty(v) }}</pre>
                            </div>
                        </div>
                    </details>
                </div>
            </li>
        </ul>
        <EmptyState
            v-else
            :icon="History"
            :title="filtered ? 'Aucun événement ne correspond' : 'Journal vide'"
            :text="
                filtered
                    ? undefined
                    : 'Chaque action et chaque incident s’inscriront ici.'
            "
            class="border-t"
        >
            <Button v-if="filtered" variant="outline" @click="reset"
                >Effacer les filtres</Button
            >
        </EmptyState>
        <Pagination :page="entries.page" :pages="entries.pages" />
    </Panel>
</template>
