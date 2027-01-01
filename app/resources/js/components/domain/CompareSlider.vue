<script setup lang="ts">
import { ref } from 'vue';

defineProps<{ before: string; after: string; width: number; height: number }>();
const at = ref(50);
</script>

<template>
    <div
        class="relative overflow-hidden rounded-lg border bg-muted select-none"
    >
        <img
            :src="after"
            :width="width"
            :height="height"
            alt="Version actuelle"
            class="block h-auto w-full"
        />
        <img
            :src="before"
            :width="width"
            :height="height"
            alt="Version précédente"
            class="absolute inset-0 size-full object-cover object-top"
            :style="{ clipPath: `inset(0 ${100 - at}% 0 0)` }"
        />
        <span
            class="pointer-events-none absolute inset-y-0 w-0.5 -translate-x-1/2 bg-primary"
            :style="{ left: `${at}%` }"
        />
        <span
            class="pointer-events-none absolute top-1/2 grid size-9 -translate-1/2 place-items-center rounded-full border-2 border-white bg-primary text-xs font-bold text-white shadow"
            :style="{ left: `${at}%` }"
            >↔</span
        >
        <span
            class="pointer-events-none absolute top-3 left-3 rounded-sm bg-black/70 px-2 py-1 text-[11px] font-medium text-white max-sm:text-[12px]"
            >Avant</span
        >
        <span
            class="pointer-events-none absolute top-3 right-3 rounded-sm bg-black/70 px-2 py-1 text-[11px] font-medium text-white max-sm:text-[12px]"
            >Après</span
        >
        <input
            v-model.number="at"
            type="range"
            min="0"
            max="100"
            aria-label="Position de la comparaison avant et après"
            class="absolute inset-0 size-full cursor-ew-resize touch-pan-y opacity-0"
        />
    </div>
</template>
