<script setup lang="ts">
import { SwitchRoot, SwitchThumb } from 'reka-ui';

const model = defineModel<boolean>({ default: false });
</script>

<template>
    <SwitchRoot
        v-model="model"
        class="relative inline-flex h-5.5 w-9.5 shrink-0 items-center rounded-full bg-input p-0.5 transition-colors outline-none after:absolute after:-inset-2.5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background disabled:cursor-not-allowed disabled:opacity-60 data-[state=checked]:bg-primary"
    >
        <SwitchThumb
            class="block size-4.5 rounded-full bg-white shadow-sm transition-transform data-[state=checked]:translate-x-4"
        />
    </SwitchRoot>
</template>
