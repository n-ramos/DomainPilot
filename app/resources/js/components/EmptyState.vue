<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';

defineProps<{ icon: LucideIcon; title: string; text?: string }>();
</script>

<template>
    <div class="flex flex-col items-center px-5 py-12 text-center">
        <span
            class="mb-4 grid size-11 place-items-center rounded-lg bg-muted text-muted-foreground"
        >
            <component :is="icon" class="size-5" stroke-width="1.75" />
        </span>
        <p class="font-semibold">{{ title }}</p>
        <p
            v-if="text"
            class="mt-1.5 max-w-md text-[13px] leading-relaxed text-muted-foreground"
        >
            {{ text }}
        </p>
        <div
            v-if="$slots.default"
            class="mt-5 flex flex-wrap justify-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
