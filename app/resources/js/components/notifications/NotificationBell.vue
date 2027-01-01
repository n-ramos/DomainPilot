<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Bell, CheckCheck } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { onBeforeUnmount, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import NotificationList from '@/components/notifications/NotificationList.vue';
import PushStatus from '@/components/notifications/PushStatus.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useNotifications } from '@/composables/useNotifications';
import { plural } from '@/lib/format';
import { notifyError } from '@/lib/flash';
import { errorMessage } from '@/lib/http';
import { index } from '@/routes/notifications';

const { items, unread, failed, refresh, readAll, start } = useNotifications();
const open = ref(false);
// Panneau sous la cloche sur ordinateur, tiroir par le bas sur téléphone.
const wide = useMediaQuery('(min-width: 640px)');

onBeforeUnmount(start());
watch(open, (o) => o && void refresh());
const markAll = () =>
    readAll().catch((e: unknown) => notifyError(errorMessage(e)));
</script>

<template>
    <component :is="wide ? PopoverRoot : Sheet" v-model:open="open">
        <component :is="wide ? PopoverTrigger : SheetTrigger" as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative"
                :aria-label="
                    unread
                        ? `Notifications, ${plural(unread, 'non lue')}`
                        : 'Notifications'
                "
            >
                <Bell class="size-4.5" stroke-width="1.75" />
                <span
                    v-if="unread"
                    class="absolute top-1 right-1 grid h-4 min-w-4 place-items-center rounded-full bg-destructive px-1 text-[10px] font-semibold text-white tabular-nums"
                    >{{ unread > 99 ? '99+' : unread }}</span
                >
            </Button>
        </component>
        <component :is="wide ? PopoverPortal : 'div'" class="contents">
            <component
                :is="wide ? PopoverContent : SheetContent"
                v-bind="
                    wide
                        ? {
                              align: 'end',
                              sideOffset: 8,
                              collisionPadding: 12,
                              'aria-labelledby': 'titre-notifications',
                          }
                        : { side: 'bottom' }
                "
                :class="
                    wide
                        ? 'z-50 flex max-h-[min(36rem,var(--reka-popover-content-available-height))] w-104 flex-col overflow-hidden rounded-xl border bg-popover text-popover-foreground shadow-lg outline-none data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0'
                        : 'max-h-[85dvh] gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]'
                "
            >
                <header
                    class="flex min-h-13 shrink-0 items-center justify-between gap-2 border-b py-2 pr-2 pl-4 max-sm:pr-12"
                >
                    <h2
                        v-if="wide"
                        id="titre-notifications"
                        class="text-[15px] font-semibold"
                    >
                        Notifications
                    </h2>
                    <template v-else>
                        <SheetTitle class="text-[15px]"
                            >Notifications</SheetTitle
                        >
                        <SheetDescription class="sr-only"
                            >Tes dernières alertes et
                            opérations</SheetDescription
                        >
                    </template>
                    <Button
                        v-if="unread"
                        variant="ghost"
                        size="sm"
                        @click="markAll"
                        ><CheckCheck />Tout marquer lu</Button
                    >
                </header>
                <div
                    class="min-h-0 flex-1 overflow-y-auto overscroll-contain"
                    :aria-busy="items === null && !failed"
                >
                    <EmptyState
                        v-if="failed"
                        :icon="Bell"
                        title="Notifications indisponibles"
                        text="Vérifie ta connexion, puis réessaie."
                        ><Button variant="outline" size="sm" @click="refresh"
                            >Réessayer</Button
                        ></EmptyState
                    >
                    <div v-else-if="items === null" class="grid gap-3 p-4">
                        <Skeleton v-for="i in 3" :key="i" class="h-12" />
                    </div>
                    <EmptyState
                        v-else-if="!items.length"
                        :icon="Bell"
                        title="Rien à signaler"
                        text="Les incidents, les rétablissements et les opérations qui t’attendent arrivent ici."
                    />
                    <NotificationList
                        v-else
                        :items="items"
                        @open="open = false"
                    />
                </div>
                <footer class="shrink-0 border-t">
                    <PushStatus class="px-4 py-3" />
                    <Button
                        as-child
                        variant="ghost"
                        class="h-11 w-full rounded-none border-t"
                        ><Link :href="index()" @click="open = false"
                            >Toutes les notifications</Link
                        ></Button
                    >
                </footer>
            </component>
        </component>
    </component>
</template>
