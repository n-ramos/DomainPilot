<script setup lang="ts">
import { computed } from 'vue';
import { state } from '@/lib/format';
import type { Tone } from '@/types';

/** Soit un état connu (`value`), soit un libellé libre et sa teinte. */
const props = defineProps<{
    value?: string | null;
    label?: string;
    tone?: Tone;
}>();

const shown = computed(() => {
    const s = state(props.value);

    return { label: props.label ?? s.label, tone: props.tone ?? s.tone };
});
const classes: Record<Tone, string> = {
    ok: 'bg-mint text-brand',
    warn: 'bg-warn-soft text-warn',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
    off: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <span
        :class="classes[shown.tone]"
        class="inline-flex items-center gap-1.5 rounded-sm px-2 py-1 text-[11px] leading-none font-semibold whitespace-nowrap before:size-1.5 before:shrink-0 before:rounded-full before:bg-current max-sm:text-[12px]"
        >{{ shown.label }}</span
    >
</template>
