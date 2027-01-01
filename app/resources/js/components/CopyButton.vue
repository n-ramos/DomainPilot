<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { useClipboard } from '@vueuse/core';
import { Button } from '@/components/ui/button';

const props = defineProps<{ value: string; label?: string; name?: string }>();
const { copy, copied } = useClipboard({ legacy: true });
</script>

<template>
    <Button
        type="button"
        variant="outline"
        size="sm"
        :aria-label="label ? undefined : `Copier ${name ?? ''}`.trim()"
        @click="copy(props.value)"
    >
        <Check v-if="copied" class="text-brand" /><Copy v-else />
        <span v-if="label" aria-live="polite">{{
            copied ? 'Copié' : label
        }}</span>
    </Button>
    <span v-if="!label" class="sr-only" role="status">{{
        copied ? 'Copié' : ''
    }}</span>
</template>
