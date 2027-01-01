<script setup lang="ts">
import { ImageOff, Lock, Monitor } from '@lucide/vue';
import { ref, watch } from 'vue';
import type { DomainCard } from '@/types';

/** Lit uniquement l'image en cache : aucune visite du site au chargement. */
const props = defineProps<{ card: DomainCard; small?: boolean }>();
const failed = ref(false);
watch(
    () => props.card.preview?.id,
    () => (failed.value = false),
);
</script>

<template>
    <span
        class="block overflow-hidden bg-muted"
        :class="small ? 'h-10 w-16 rounded-sm border' : 'aspect-[16/10] w-full'"
    >
        <img
            v-if="card.preview && !failed"
            :src="card.preview.thumb"
            :alt="small ? '' : `Aperçu de ${card.unicode}`"
            loading="lazy"
            decoding="async"
            width="480"
            height="300"
            class="size-full object-cover object-top"
            @error="failed = true"
        />
        <span
            v-else
            class="flex size-full flex-col items-center justify-center gap-2 text-xs text-muted-foreground"
        >
            <component
                :is="failed ? ImageOff : card.hosts ? Monitor : Lock"
                :class="small ? 'size-4' : 'size-6'"
                stroke-width="1.5"
            />
            <template v-if="!small">{{
                failed
                    ? 'Image illisible'
                    : card.hosts
                      ? 'Aucune capture'
                      : 'Aucun site associé'
            }}</template>
        </span>
    </span>
</template>
