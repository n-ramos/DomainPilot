<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Settings2 } from '@lucide/vue';
import SiteThumb from '@/components/domain/SiteThumb.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { cardStatus, domainTab, protection } from '@/lib/domain';
import { ago } from '@/lib/format';
import { show } from '@/routes/domains';
import type { DomainCard } from '@/types';

defineProps<{ domains: DomainCard[] }>();
</script>

<template>
    <ul
        class="grid grid-cols-[repeat(auto-fill,minmax(min(100%,285px),1fr))] gap-4 border-t p-4"
    >
        <li
            v-for="d in domains"
            :key="d.id"
            class="flex min-w-0 flex-col overflow-hidden rounded-[11px] border bg-card"
        >
            <Link
                :href="d.preview ? domainTab(d.id, 'apercu') : show(d.id)"
                :class="d.preview ? '' : 'max-sm:hidden'"
                class="block border-b outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
            >
                <SiteThumb :card="d" />
                <span v-if="!d.preview" class="sr-only">{{ d.unicode }}</span>
            </Link>
            <div class="flex flex-1 flex-col gap-3 p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <Link
                            :href="show(d.id)"
                            class="tap block rounded-sm font-semibold [overflow-wrap:anywhere] outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring"
                            >{{ d.unicode }}</Link
                        >
                        <p
                            class="mt-0.5 truncate text-xs text-muted-foreground"
                        >
                            {{ d.project?.name ?? d.registrar
                            }}{{ d.sites > 1 ? ` · ${d.sites} sites` : '' }}
                        </p>
                    </div>
                    <StatusTag v-bind="cardStatus(d)" />
                </div>
                <p
                    v-if="d.incident"
                    class="text-xs leading-relaxed"
                    :class="
                        d.health === 'down'
                            ? 'text-danger'
                            : 'text-muted-foreground'
                    "
                >
                    {{ d.incident }}
                </p>
                <StatusTag
                    class="self-start"
                    :label="
                        d.protection.level === 'none'
                            ? 'Sans Cloudflare'
                            : `Cloudflare : ${protection(d.protection).label}`
                    "
                    :tone="protection(d.protection).tone"
                    :title="protection(d.protection).hint"
                />
                <div class="mt-auto flex items-center justify-between gap-2">
                    <span class="text-xs text-muted-foreground">{{
                        d.preview
                            ? `Capture ${ago(d.preview.captured_at)}`
                            : (d.server ?? 'Sans serveur')
                    }}</span>
                    <Button as-child variant="ghost" size="sm" class="-mr-2">
                        <Link :href="show(d.id)"
                            ><Settings2 stroke-width="1.75" />Gérer</Link
                        >
                    </Button>
                </div>
            </div>
        </li>
    </ul>
</template>
