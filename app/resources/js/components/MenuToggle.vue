<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useSidebar } from '@/components/ui/sidebar';

const { toggleSidebar, open, isMobile } = useSidebar();
const page = usePage();
/** Menu ouvert, le bouton de mise à jour se voit déjà. */
const hinted = computed(() => isMobile.value && !!page.props.update);
</script>

<template>
    <Button
        variant="ghost"
        size="icon"
        class="relative -ml-2"
        :aria-label="
            !isMobile && open
                ? 'Réduire le menu'
                : hinted
                  ? 'Ouvrir le menu, mise à jour disponible'
                  : 'Ouvrir le menu'
        "
        @click="toggleSidebar"
        ><slot /><span
            v-if="hinted"
            aria-hidden="true"
            class="absolute top-1.5 right-1.5 size-2 rounded-full bg-primary ring-2 ring-background"
    /></Button>
</template>
