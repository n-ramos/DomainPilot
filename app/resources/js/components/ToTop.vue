<script setup lang="ts">
import { ArrowUp } from '@lucide/vue';
import { usePreferredReducedMotion, useWindowScroll } from '@vueuse/core';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

const { y } = useWindowScroll();
const motion = usePreferredReducedMotion();
const visible = computed(() => y.value > 600);

function toTop() {
    window.scrollTo({
        top: 0,
        behavior: motion.value === 'reduce' ? 'auto' : 'smooth',
    });
    // Le bouton disparaît en haut : le clavier repart du contenu.
    document.getElementById('contenu')?.focus({ preventScroll: true });
}
</script>

<template>
    <Button
        v-if="visible"
        variant="outline"
        size="icon"
        aria-label="Remonter en haut de la page"
        title="Remonter en haut de la page"
        class="fixed right-4 bottom-[max(1rem,env(safe-area-inset-bottom))] z-30 size-11 rounded-full bg-card shadow-lg"
        @click="toTop"
        ><ArrowUp class="size-5"
    /></Button>
</template>
