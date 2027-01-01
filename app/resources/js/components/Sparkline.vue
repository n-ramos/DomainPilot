<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ values: number[] }>();

const path = computed(() => {
    const min = Math.min(...props.values);
    const span = Math.max(...props.values) - min || 1;
    const step = 96 / (props.values.length - 1);

    return props.values
        .map(
            (v, i) =>
                `${i ? 'L' : 'M'}${(2 + i * step).toFixed(1)} ${(31 - ((v - min) / span) * 27).toFixed(1)}`,
        )
        .join('');
});
</script>

<template>
    <svg
        v-if="values.length > 2"
        viewBox="0 0 100 35"
        aria-hidden="true"
        class="text-up"
    >
        <path
            :d="path"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linejoin="round"
        />
    </svg>
</template>
