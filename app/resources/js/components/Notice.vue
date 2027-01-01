<script setup lang="ts">
import { CircleAlert, Info, TriangleAlert } from '@lucide/vue';
import type { Tone } from '@/types';

withDefaults(defineProps<{ tone?: Tone; title?: string }>(), { tone: 'off' });

const classes: Record<Tone, string> = {
    ok: 'bg-mint text-brand',
    warn: 'bg-warn-soft text-warn',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
    off: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <div
        :role="tone === 'danger' ? 'alert' : undefined"
        :class="classes[tone]"
        class="flex gap-3 rounded-md p-3.5 text-[13px] leading-relaxed"
    >
        <component
            :is="
                tone === 'danger'
                    ? CircleAlert
                    : tone === 'warn'
                      ? TriangleAlert
                      : Info
            "
            class="mt-0.5 size-4 shrink-0"
            stroke-width="1.75"
        />
        <div class="min-w-0 flex-1 [overflow-wrap:anywhere]">
            <p v-if="title" class="font-semibold">{{ title }}</p>
            <slot />
        </div>
    </div>
</template>
