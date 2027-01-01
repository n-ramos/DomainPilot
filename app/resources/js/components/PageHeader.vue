<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{ title: string; text?: string }>();
</script>

<template>
    <Head :title="title" />
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
        <div class="min-w-0">
            <h1
                class="flex flex-wrap items-center gap-x-3 gap-y-2 text-2xl leading-tight font-[650] break-words sm:text-[28px]"
            >
                <span class="min-w-0 [overflow-wrap:anywhere]">{{
                    title
                }}</span>
                <slot name="tag" />
            </h1>
            <p v-if="text" class="mt-1.5 text-[13px] text-muted-foreground">
                {{ text }}
            </p>
        </div>
        <div v-if="$slots.default" class="flex flex-wrap items-center gap-2">
            <slot />
        </div>
    </div>
</template>
