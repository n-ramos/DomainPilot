<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { PanelLeft, SunMoon } from '@lucide/vue';
import { computed } from 'vue';
import AppDialogs from '@/components/AppDialogs.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import NotificationBell from '@/components/notifications/NotificationBell.vue';
import StatusTag from '@/components/StatusTag.vue';
import ToTop from '@/components/ToTop.vue';
import { Button } from '@/components/ui/button';
import { SidebarInset, SidebarProvider } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';
import MenuToggle from '@/components/MenuToggle.vue';
import { useAppearance } from '@/composables/useAppearance';

const page = usePage();
const { resolvedAppearance, updateAppearance } = useAppearance();

const SECTIONS: [string, string][] = [
    ['/domaines/nouveau', 'Ajouter un domaine'],
    ['/domaines', 'Domaines'],
    ['/zones-dns', 'Zones DNS'],
    ['/serveurs', 'Serveurs'],
    ['/messagerie', 'Messagerie'],
    ['/securite', 'Sécurité'],
    ['/search-console', 'Search Console'],
    ['/monitoring', 'Monitoring'],
    ['/stockage', 'Stockage'],
    ['/journal', 'Journal'],
    ['/notifications', 'Notifications'],
    ['/connexions', 'Connexions'],
    ['/operations', 'Suivi d’opération'],
    ['/parametres', 'Paramètres'],
];
const section = computed(
    () =>
        SECTIONS.find(([prefix]) => page.url.startsWith(prefix))?.[1] ??
        'Vue d’ensemble',
);
</script>

<template>
    <SidebarProvider :default-open="page.props.sidebarOpen">
        <a
            href="#contenu"
            class="sr-only z-50 rounded-md bg-primary px-4 py-2 text-white focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
            >Aller au contenu</a
        >
        <AppSidebar />
        <SidebarInset class="min-w-0 bg-background">
            <header
                class="flex h-[calc(3.875rem+env(safe-area-inset-top))] shrink-0 items-center justify-between gap-3 border-b px-3 pt-[env(safe-area-inset-top)] text-[13px] min-[851px]:px-[3vw]"
            >
                <div class="flex min-w-0 items-center gap-2">
                    <MenuToggle><PanelLeft stroke-width="1.75" /></MenuToggle>
                    <span
                        v-if="page.props.workspace"
                        class="hidden max-w-60 truncate text-muted-foreground min-[851px]:inline"
                        >{{ page.props.workspace }}&ensp;/</span
                    >
                    <span class="truncate font-medium">{{ section }}</span>
                </div>
                <div class="flex items-center gap-1">
                    <StatusTag
                        v-if="page.props.demo"
                        label="Démo locale"
                        tone="off"
                        class="mr-1"
                    />
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            resolvedAppearance === 'dark'
                                ? 'Passer en thème clair'
                                : 'Passer en thème sombre'
                        "
                        @click="
                            updateAppearance(
                                resolvedAppearance === 'dark'
                                    ? 'light'
                                    : 'dark',
                            )
                        "
                        ><SunMoon class="size-4.5" stroke-width="1.75"
                    /></Button>
                    <NotificationBell />
                </div>
            </header>
            <div
                id="contenu"
                tabindex="-1"
                class="mx-auto flex w-full max-w-[1450px] min-w-0 flex-col gap-5 px-4 pt-6 pb-20 outline-none min-[851px]:px-[3vw] min-[851px]:pt-8"
            >
                <slot />
            </div>
        </SidebarInset>
        <ToTop />
        <AppDialogs />
        <Toaster
            position="bottom-right"
            close-button
            :offset="{ bottom: '76px' }"
            :mobile-offset="{ bottom: '76px' }"
            :toast-options="{ closeButtonAriaLabel: 'Fermer le message' }"
        />
    </SidebarProvider>
</template>
