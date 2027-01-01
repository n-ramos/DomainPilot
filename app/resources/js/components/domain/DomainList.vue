<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { LayoutGrid, List } from '@lucide/vue';
import { computed } from 'vue';
import DomainGrid from '@/components/domain/DomainGrid.vue';
import DomainTable from '@/components/domain/DomainTable.vue';
import Segmented from '@/components/Segmented.vue';
import { update } from '@/routes/preferences';
import type { DomainCard } from '@/types';

defineProps<{ domains: DomainCard[]; title: string }>();
const page = usePage();
const view = computed({
    get: () => page.props.auth.user.preferences.view ?? 'grid',
    set: (value) =>
        router.patch(
            update().url,
            { view: value },
            { preserveScroll: true, preserveState: true },
        ),
});
</script>

<template>
    <section class="min-w-0 overflow-hidden panel">
        <div
            class="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5"
        >
            <h2 class="text-[17px] font-semibold">{{ title }}</h2>
            <div class="flex flex-wrap items-center gap-2 max-sm:w-full">
                <Segmented
                    v-model="view"
                    label="Affichage"
                    :options="[
                        { value: 'grid', label: 'Grille', icon: LayoutGrid },
                        { value: 'table', label: 'Tableau', icon: List },
                    ]"
                />
                <slot name="filters" />
            </div>
        </div>
        <slot name="chips" />
        <slot v-if="!domains.length" name="empty" />
        <DomainGrid v-else-if="view === 'grid'" :domains="domains" />
        <DomainTable v-else :domains="domains" />
        <slot name="footer" />
    </section>
</template>
