<script setup lang="ts">
import { computed } from 'vue';
import { number } from '@/lib/format';
import type { SearchTotals } from '@/types';

const props = defineProps<{ current: SearchTotals; previous: SearchTotals }>();

function delta(
    now: number | null,
    before: number | null,
    lowerIsBetter = false,
) {
    if (!before || now === null) {
        return null;
    }

    const change = ((now - before) / before) * 100;

    if (Math.abs(change) < 0.5) {
        return { text: 'Stable', good: null };
    }

    return {
        text: `${change > 0 ? '+' : '−'}${number(Math.abs(change))} %`,
        good: lowerIsBetter ? change < 0 : change > 0,
    };
}

const items = computed(() => {
    const { current: c, previous: p } = props;

    return [
        {
            label: 'Clics',
            value: number(c.clicks),
            delta: delta(c.clicks, p.clicks),
        },
        {
            label: 'Impressions',
            value: number(c.impressions),
            delta: delta(c.impressions, p.impressions),
        },
        {
            label: 'CTR',
            value: c.ctr === null ? '—' : `${number(c.ctr * 100, 2)} %`,
            delta: delta(c.ctr, p.ctr),
        },
        {
            label: 'Position',
            value: c.position === null ? '—' : number(c.position, 1),
            delta: delta(c.position, p.position, true),
        },
    ];
});
</script>

<template>
    <dl class="grid grid-cols-2 gap-2.5 sm:gap-4 xl:grid-cols-4">
        <div v-for="i in items" :key="i.label" class="panel p-3.5 sm:p-5">
            <dt class="text-xs font-semibold sm:text-sm">{{ i.label }}</dt>
            <dd
                class="mt-3 mb-1.5 text-[27px] leading-none font-[650] tracking-[-0.03em] whitespace-nowrap tabular-nums"
            >
                {{ i.value }}
            </dd>
            <dd
                class="text-[11px] max-sm:text-[12px]"
                :class="
                    i.delta?.good === true
                        ? 'text-brand'
                        : i.delta?.good === false
                          ? 'text-warn'
                          : 'text-muted-foreground'
                "
            >
                {{
                    i.delta
                        ? `${i.delta.text} par rapport à la période précédente`
                        : 'Pas de comparaison disponible'
                }}
            </dd>
        </div>
    </dl>
</template>
