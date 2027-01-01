<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import SiteThumb from '@/components/domain/SiteThumb.vue';
import StatusTag from '@/components/StatusTag.vue';
import UptimeBars from '@/components/UptimeBars.vue';
import { cardStatus, expiry, protection } from '@/lib/domain';
import { date, percent } from '@/lib/format';
import { show } from '@/routes/domains';
import type { DomainCard } from '@/types';

defineProps<{ domains: DomainCard[] }>();
const th =
    'border-t bg-muted px-5 py-2.5 text-left text-xs font-medium whitespace-nowrap text-muted-foreground';
const td = 'border-t px-5 py-3.5';
</script>

<template>
    <div class="hidden min-w-0 overflow-x-auto sm:block">
        <table class="w-full border-collapse text-[13px]">
            <thead>
                <tr>
                    <th scope="col" :class="th">Domaine</th>
                    <th scope="col" :class="th">État</th>
                    <th scope="col" :class="th">Cloudflare</th>
                    <th scope="col" :class="[th, 'hidden xl:table-cell']">
                        Serveur
                    </th>
                    <th scope="col" :class="[th, 'hidden lg:table-cell']">
                        Disponibilité · 24 h
                    </th>
                    <th scope="col" :class="[th, 'text-right']">Expiration</th>
                    <th scope="col" :class="th">
                        <span class="sr-only">Ouvrir</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="d in domains"
                    :key="d.id"
                    class="relative transition-colors hover:bg-accent/60"
                >
                    <td :class="td">
                        <div class="flex items-center gap-3">
                            <SiteThumb :card="d" small class="shrink-0" />
                            <div class="min-w-0">
                                <Link
                                    :href="show(d.id)"
                                    class="font-semibold [overflow-wrap:anywhere] outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    >{{ d.unicode }}</Link
                                >
                                <p class="text-xs text-muted-foreground">
                                    {{ d.registrar
                                    }}{{
                                        d.sites > 1 ? ` · ${d.sites} sites` : ''
                                    }}
                                </p>
                            </div>
                        </div>
                    </td>
                    <td :class="td"><StatusTag v-bind="cardStatus(d)" /></td>
                    <td :class="td">
                        <StatusTag
                            :label="protection(d.protection).label"
                            :tone="protection(d.protection).tone"
                            :title="protection(d.protection).hint"
                        />
                    </td>
                    <td :class="[td, 'hidden whitespace-nowrap xl:table-cell']">
                        {{ d.server ?? '—' }}
                    </td>
                    <td :class="[td, 'hidden lg:table-cell']">
                        <UptimeBars
                            v-if="d.bars.some(Boolean)"
                            :bars="d.bars"
                            :label="`Disponibilité ${percent(d.uptime)} sur 30 jours, détail sur 24 heures`"
                        />
                        <template v-else>—</template>
                    </td>
                    <td
                        :class="[
                            td,
                            'text-right whitespace-nowrap tabular-nums',
                        ]"
                        :title="date(d.expires_at)"
                    >
                        <StatusTag
                            v-if="expiry(d.expires_at).soon"
                            :label="expiry(d.expires_at).label"
                            :tone="d.auto_renew ? 'info' : 'warn'"
                        />
                        <template v-else>{{
                            expiry(d.expires_at).label
                        }}</template>
                    </td>
                    <td :class="[td, 'w-10 pl-0 text-muted-foreground']">
                        <ChevronRight class="size-4" />
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <ul class="divide-y border-t sm:hidden">
        <li v-for="d in domains" :key="d.id">
            <Link
                :href="show(d.id)"
                class="flex items-center gap-3 px-4 py-3.5 outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
            >
                <SiteThumb :card="d" small class="shrink-0" />
                <span class="min-w-0 flex-1">
                    <b class="block font-semibold [overflow-wrap:anywhere]">{{
                        d.unicode
                    }}</b>
                    <span
                        class="text-xs whitespace-nowrap text-muted-foreground"
                        >Expire :
                        {{
                            d.expires_at
                                ? expiry(d.expires_at).label
                                : 'inconnu'
                        }}</span
                    >
                    <span class="block text-xs text-muted-foreground">{{
                        protection(d.protection).hint
                    }}</span>
                </span>
                <StatusTag v-bind="cardStatus(d)" />
            </Link>
        </li>
    </ul>
</template>
