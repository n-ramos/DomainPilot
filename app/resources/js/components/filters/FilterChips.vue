<script setup lang="ts">
import { X } from '@lucide/vue';
import { computed } from 'vue';
import type { FilterGroup } from '@/components/filters/types';
import { Button } from '@/components/ui/button';

/** Filtres actifs, chacun retirable sans rouvrir le panneau. */
const props = defineProps<{
    groups: FilterGroup[];
    filters: Record<string, string>;
}>();
defineEmits<{ remove: [key: string] }>();

const active = computed(() =>
    props.groups
        .filter((g) => props.filters[g.key])
        .map((g) => ({
            key: g.key,
            label: g.label,
            value:
                g.options.find((o) => o.value === props.filters[g.key])
                    ?.label ?? props.filters[g.key],
        })),
);
</script>

<template>
    <ul
        v-if="active.length"
        class="flex flex-wrap gap-2 px-4 pb-4 sm:px-5"
        aria-label="Filtres actifs"
    >
        <li v-for="a in active" :key="a.key" class="min-w-0">
            <Button
                variant="outline"
                size="sm"
                class="max-w-full"
                :aria-label="`Retirer le filtre ${a.label} : ${a.value}`"
                @click="$emit('remove', a.key)"
                ><span class="truncate"
                    ><span class="text-muted-foreground">{{ a.label }} :</span>
                    {{ a.value }}</span
                ><X
            /></Button>
        </li>
    </ul>
</template>
