<script setup lang="ts">
defineProps<{ title?: string; text?: string; flush?: boolean }>();
</script>

<template>
    <section class="min-w-0 overflow-hidden panel">
        <header
            v-if="title || $slots.actions"
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 px-4 pt-4 sm:px-5 sm:pt-5"
            :class="flush ? 'pb-4 sm:pb-5' : ''"
        >
            <div class="min-w-0">
                <h2 class="text-[17px] leading-snug font-semibold">
                    {{ title }}
                </h2>
                <p
                    v-if="text"
                    class="mt-1 text-[13px] leading-relaxed text-muted-foreground"
                >
                    {{ text }}
                </p>
            </div>
            <div
                v-if="$slots.actions"
                class="flex flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </header>
        <div :class="flush ? '' : 'p-4 sm:p-5'">
            <slot />
        </div>
    </section>
</template>
