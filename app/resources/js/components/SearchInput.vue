<script setup lang="ts">
import { Search } from '@lucide/vue';

const model = defineModel<string>();
defineProps<{ label: string; placeholder: string }>();
</script>

<template>
    <span class="relative block min-w-0">
        <Search
            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
        />
        <input
            v-model="model"
            type="search"
            enterkeyhint="search"
            :aria-label="label"
            :placeholder="placeholder"
            class="control pl-9"
        />
    </span>
</template>
