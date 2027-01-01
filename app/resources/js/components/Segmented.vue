<script setup lang="ts" generic="T extends string | number | boolean">
import type { LucideIcon } from '@lucide/vue';

defineProps<{
    label: string;
    options: { value: T; label: string; icon?: LucideIcon }[];
}>();
const model = defineModel<T>();
</script>

<template>
    <div
        role="radiogroup"
        :aria-label="label"
        class="inline-flex flex-wrap gap-1 rounded-md border bg-card p-1"
    >
        <label
            v-for="o in options"
            :key="String(o.value)"
            class="relative flex h-7.5 cursor-pointer items-center gap-1.5 rounded-sm px-3 text-[13px] font-medium whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground has-checked:bg-mint has-checked:text-brand has-focus-visible:ring-2 has-focus-visible:ring-ring pointer-coarse:h-10"
        >
            <input
                v-model="model"
                type="radio"
                :name="label"
                :value="o.value"
                class="absolute inset-0 cursor-pointer appearance-none opacity-0"
            />
            <component :is="o.icon" v-if="o.icon" class="size-4" />{{ o.label }}
        </label>
    </div>
</template>
