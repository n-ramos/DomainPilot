<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight, Network, Search } from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
import Panel from '@/components/Panel.vue';
import SearchInput from '@/components/SearchInput.vue';
import StatusTag from '@/components/StatusTag.vue';
import { useFilters } from '@/composables/useFilters';
import { domainTab } from '@/lib/domain';
import { ago, plural } from '@/lib/format';

const props = defineProps<{
    zones: {
        data: {
            id: number;
            unicode: string;
            provider: string;
            status: string;
            records: number;
            synced_at: string | null;
            issues: number;
        }[];
        page: number;
        pages: number;
        total: number;
    };
    filters: Record<string, string>;
}>();
const { filters } = useFilters(['q'] as const, props.filters, [
    'zones',
    'filters',
]);
</script>

<template>
    <PageHeader
        title="Zones DNS"
        text="Choisis une zone pour consulter ou modifier ses entrées."
    />
    <Panel :title="plural(zones.total, 'zone')" flush>
        <template v-if="zones.total > 8 || filters.q" #actions>
            <SearchInput
                v-model="filters.q"
                label="Rechercher une zone"
                placeholder="Rechercher une zone…"
                class="sm:w-60"
            />
        </template>
        <ul v-if="zones.data.length" class="divide-y border-t">
            <li v-for="z in zones.data" :key="z.id">
                <Link
                    :href="domainTab(z.id, 'zone')"
                    class="flex items-center gap-4 px-4 py-3.5 outline-none hover:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5"
                >
                    <span class="min-w-0 flex-1">
                        <b
                            class="block font-semibold [overflow-wrap:anywhere]"
                            >{{ z.unicode }}</b
                        >
                        <span class="text-xs text-muted-foreground"
                            >{{ z.provider }}, {{ plural(z.records, 'entrée')
                            }}<template v-if="z.synced_at"
                                >, relue {{ ago(z.synced_at) }}</template
                            ></span
                        >
                    </span>
                    <StatusTag
                        v-if="z.issues"
                        :label="plural(z.issues, 'conflit')"
                        tone="danger"
                    />
                    <StatusTag v-else :value="z.status" />
                    <ChevronRight class="size-4 text-muted-foreground" />
                </Link>
            </li>
        </ul>
        <EmptyState
            v-else
            :icon="filters.q ? Search : Network"
            :title="filters.q ? 'Aucune zone ne correspond' : 'Aucune zone'"
            :text="
                filters.q
                    ? 'Essaie un autre nom.'
                    : 'Chaque domaine ajouté ouvre sa zone ici, même si son DNS reste chez un autre fournisseur.'
            "
            class="border-t"
        />
        <Pagination :page="zones.page" :pages="zones.pages" />
    </Panel>
</template>
