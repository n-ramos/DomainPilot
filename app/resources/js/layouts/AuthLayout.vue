<script setup lang="ts">
import { Orbit } from '@lucide/vue';

defineProps<{ title?: string; description?: string }>();
</script>

<template>
    <main
        class="flex min-h-dvh flex-col items-center justify-center bg-background p-5"
    >
        <div class="w-full max-w-sm">
            <div class="mb-7 flex flex-col items-center text-center">
                <span
                    class="mb-5 grid size-11 place-items-center rounded-lg bg-primary text-white"
                    ><Orbit class="size-7" stroke-width="1.75"
                /></span>
                <h1 class="text-2xl font-[650]">{{ title }}</h1>
                <p
                    class="mt-2 text-[13px] leading-relaxed text-muted-foreground"
                >
                    {{ description }}
                </p>
            </div>
            <div class="panel p-5 sm:p-6"><slot /></div>
        </div>
    </main>
</template>
