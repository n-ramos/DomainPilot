<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    BellRing,
    CircleAlert,
    CircleCheck,
    CircleFadingArrowUp,
    CircleX,
    Eye,
    Globe,
    ListChecks,
    TriangleAlert,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { ago, dateTime } from '@/lib/format';
import { open } from '@/routes/notifications';
import type { NotificationRow, Tone } from '@/types';

defineProps<{ items: NotificationRow[] }>();
const emit = defineEmits<{ open: [] }>();

const LOOKS: Record<NotificationRow['kind'], [LucideIcon, Tone]> = {
    alert: [CircleX, 'danger'],
    warning: [TriangleAlert, 'warn'],
    resolved: [CircleCheck, 'ok'],
    visual: [Eye, 'warn'],
    action: [CircleAlert, 'warn'],
    failed: [CircleX, 'danger'],
    done: [ListChecks, 'ok'],
    sync: [Globe, 'info'],
    update: [CircleFadingArrowUp, 'info'],
    test: [BellRing, 'off'],
};
const TINTS: Record<Tone, string> = {
    ok: 'bg-mint text-brand',
    warn: 'bg-warn-soft text-warn',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
    off: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <ul class="divide-y">
        <li v-for="n in items" :key="n.id">
            <Link
                :href="open(n.id)"
                class="relative flex gap-3 py-3 pr-4 pl-7 text-[13px] outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
                :class="n.read ? '' : 'bg-muted/60'"
                @click="emit('open')"
            >
                <span
                    v-if="!n.read"
                    class="absolute top-6 left-3 size-1.5 rounded-full bg-brand"
                    ><span class="sr-only">Non lue</span></span
                >
                <span
                    class="grid size-8 shrink-0 place-items-center rounded-lg"
                    :class="TINTS[LOOKS[n.kind][1]]"
                    aria-hidden="true"
                    ><component
                        :is="LOOKS[n.kind][0]"
                        class="size-4"
                        stroke-width="1.75"
                /></span>
                <span class="min-w-0 flex-1">
                    <span class="flex items-baseline justify-between gap-3">
                        <span
                            class="min-w-0 [overflow-wrap:anywhere]"
                            :class="n.read ? 'font-medium' : 'font-semibold'"
                            >{{ n.title }}</span
                        >
                        <time
                            :datetime="n.at"
                            :title="dateTime(n.at)"
                            class="shrink-0 text-xs text-muted-foreground"
                            >{{ ago(n.at) }}</time
                        >
                    </span>
                    <span
                        class="mt-0.5 block leading-relaxed [overflow-wrap:anywhere] text-muted-foreground"
                        >{{ n.body }}</span
                    >
                </span>
            </Link>
        </li>
    </ul>
</template>
