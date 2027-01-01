<script setup lang="ts">
/** Ligne « libellé, détail, valeur ou action » des panneaux. */
defineProps<{ title: string; text?: string | null }>();
</script>

<template>
    <div
        data-row
        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 border-b py-3.5 first:pt-0 last:pb-0 [&:not(:has(+[data-row]))]:border-b-0"
    >
        <div class="min-w-0 flex-1 basis-44">
            <p class="font-medium [overflow-wrap:anywhere]">{{ title }}</p>
            <p
                v-if="text"
                class="mt-0.5 text-xs leading-relaxed text-muted-foreground"
            >
                {{ text }}
            </p>
            <slot name="detail" />
        </div>
        <div class="flex max-w-full flex-wrap items-center gap-2">
            <slot />
        </div>
    </div>
</template>
