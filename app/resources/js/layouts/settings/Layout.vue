<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onMounted, useTemplateRef } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { edit as appearance } from '@/routes/appearance';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
import { show as update } from '@/routes/update';
import { edit as workspace } from '@/routes/workspace';

const page = usePage();
const { isCurrentUrl } = useCurrentUrl();
// Sur mobile, la barre défile : l'onglet courant doit être visible à l'arrivée.
const tabs = useTemplateRef('tabs');
onMounted(() => {
    const active = tabs.value?.querySelector<HTMLElement>('[aria-current]');

    if (tabs.value && active) {
        tabs.value.scrollLeft =
            active.offsetLeft -
            tabs.value.offsetLeft -
            (tabs.value.clientWidth - active.clientWidth) / 2;
    }
});
const items = computed(() => [
    { title: 'Profil', href: profile() },
    { title: 'Sécurité', href: security() },
    { title: 'Apparence', href: appearance() },
    ...(page.props.auth.user.owner
        ? [
              { title: 'Espace de travail', href: workspace() },
              { title: 'Mise à jour', href: update() },
          ]
        : []),
]);
</script>

<template>
    <div>
        <h1 class="text-2xl font-[650] sm:text-[28px]">Paramètres</h1>
        <p class="mt-1.5 text-[13px] text-muted-foreground">
            Ton compte, ta sécurité et les réglages communs.
        </p>
    </div>
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[200px_minmax(0,1fr)]">
        <nav
            ref="tabs"
            aria-label="Paramètres"
            class="flex gap-1 overflow-x-auto lg:flex-col"
        >
            <Link
                v-for="item in items"
                :key="item.title"
                :href="item.href"
                :aria-current="isCurrentUrl(item.href) ? 'page' : undefined"
                class="rounded-md px-3 py-2.5 text-[13px] font-medium whitespace-nowrap text-muted-foreground outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring aria-[current=page]:bg-mint aria-[current=page]:font-semibold aria-[current=page]:text-brand pointer-coarse:py-3"
                >{{ item.title }}</Link
            >
        </nav>
        <div class="flex max-w-3xl min-w-0 flex-col gap-5"><slot /></div>
    </div>
</template>
