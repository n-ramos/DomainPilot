<script setup lang="ts" generic="T extends string | number | boolean | null">
import { ChevronDown } from '@lucide/vue';

/** Liste native : clavier, mobile et lecteur d'écran sans code. */
defineProps<{ options: { value: T; label: string; disabled?: boolean }[] }>();
const model = defineModel<T>();
defineOptions({ inheritAttrs: false });
</script>

<template>
    <span class="relative block min-w-0">
        <select
            v-model="model"
            v-bind="$attrs"
            class="control appearance-none truncate pr-9"
        >
            <option
                v-for="o in options"
                :key="String(o.value)"
                :value="o.value"
                :disabled="o.disabled"
            >
                {{ o.label }}
            </option>
        </select>
        <ChevronDown
            class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground"
        />
    </span>
</template>
