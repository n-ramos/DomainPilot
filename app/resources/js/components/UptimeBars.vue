<script setup lang="ts">
import { computed } from 'vue';
import type { Bar } from '@/types';

const props = defineProps<{ bars: Bar[]; label: string; tall?: boolean }>();

/** La hauteur distingue aussi l'état : les couleurs seules sont trop proches. */
const colors: Record<string, string> = {
    up: 'bg-up',
    down: 'h-2/5 self-end bg-down',
    maintenance: 'h-3/5 self-end bg-info',
    unknown: 'h-4/5 self-end bg-degraded',
};
const summary = computed(() => {
    const n = (v: Bar) => props.bars.filter((b) => b === v).length;

    if (!props.bars.some(Boolean)) {
        return `${props.label} : aucune mesure`;
    }

    return `${props.label} : ${n('up')} tranches en ligne, ${n('down')} en panne${n('maintenance') ? `, ${n('maintenance')} en maintenance` : ''}${n('unknown') ? `, ${n('unknown')} à l’état inconnu` : ''}, ${n(null)} sans mesure`;
});
</script>

<template>
    <div
        role="img"
        :aria-label="summary"
        :title="summary"
        class="flex min-w-21.5 gap-0.5"
        :class="tall ? 'h-8' : 'h-5'"
    >
        <i
            v-for="(bar, i) in bars"
            :key="i"
            class="flex-1 rounded-[2px]"
            :class="bar ? colors[bar] : 'bg-border'"
        />
    </div>
</template>
