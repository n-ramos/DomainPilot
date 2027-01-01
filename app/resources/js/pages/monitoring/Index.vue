<script setup lang="ts">
import { Link, usePoll } from '@inertiajs/vue3';
import { Activity } from '@lucide/vue';
import { ref } from 'vue';
import IncidentList from '@/components/domain/IncidentList.vue';
import MaintenanceDialog from '@/components/domain/MaintenanceDialog.vue';
import WindowList from '@/components/domain/WindowList.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import UptimeBars from '@/components/UptimeBars.vue';
import { domainTab } from '@/lib/domain';
import { date, daysUntil, percent } from '@/lib/format';
import type { Bar, Incident, MaintenanceWindow, Ref } from '@/types';

type Row = {
    id: number;
    domain_id: number;
    fqdn: string;
    enabled: boolean;
    interval: number;
    down: boolean;
    day: number | null;
    month: number | null;
    latency: number | null;
    bars: Bar[];
    certificate: string | null;
};
defineProps<{
    hosts: { data: Row[]; page: number; pages: number; total: number };
    domains: Ref[];
    incidents: Incident[];
    windows: MaintenanceWindow[];
}>();
usePoll(60_000);
const planning = ref(false);
const status = (h: Row) =>
    !h.enabled
        ? 'disabled'
        : h.down
          ? 'down'
          : h.bars.some(Boolean)
            ? 'up'
            : 'unknown';
const expiring = (h: Row) =>
    h.certificate !== null && daysUntil(h.certificate) <= 14;
const th = 'px-4 py-2.5 font-medium whitespace-nowrap';
</script>

<template>
    <PageHeader
        title="Monitoring"
        text="Disponibilité mesurée depuis ce serveur, certificats et incidents."
    >
        <Button v-if="hosts.total" variant="outline" @click="planning = true"
            >Planifier une maintenance</Button
        >
    </PageHeader>
    <Panel title="Sites" flush>
        <EmptyState
            v-if="!hosts.total"
            :icon="Activity"
            title="Aucun site à surveiller"
            text="Associe une route à un domaine : la surveillance s’active depuis sa configuration."
            class="border-t"
        />
        <template v-else>
            <div class="hidden min-w-0 overflow-x-auto border-t md:block">
                <table class="w-full text-[13px]">
                    <thead>
                        <tr
                            class="bg-muted text-left text-xs text-muted-foreground"
                        >
                            <th scope="col" :class="[th, 'pl-5']">Site</th>
                            <th scope="col" :class="th">État</th>
                            <th scope="col" :class="th">
                                Disponibilité · 24 h
                            </th>
                            <th scope="col" :class="[th, 'text-right']">
                                30 jours
                            </th>
                            <th
                                scope="col"
                                :class="[th, 'hidden text-right lg:table-cell']"
                            >
                                Latence
                            </th>
                            <th
                                scope="col"
                                :class="[
                                    th,
                                    'hidden pr-5 text-right lg:table-cell',
                                ]"
                            >
                                Certificat
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="h in hosts.data"
                            :key="h.id"
                            class="relative hover:bg-accent/60"
                        >
                            <td class="py-3.5 pr-4 pl-5">
                                <Link
                                    :href="`${domainTab(h.domain_id, 'monitoring')}#site-${h.id}`"
                                    class="font-semibold [overflow-wrap:anywhere] outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    >{{ h.fqdn }}</Link
                                >
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        h.enabled
                                            ? `Toutes les ${h.interval} min`
                                            : 'Aucun contrôle ni alerte'
                                    }}
                                </p>
                            </td>
                            <td class="px-4">
                                <StatusTag
                                    :value="status(h)"
                                    :label="
                                        h.enabled ? undefined : 'Non surveillé'
                                    "
                                />
                            </td>
                            <td class="w-60 px-4">
                                <UptimeBars
                                    :bars="h.bars"
                                    :label="`${h.fqdn}, ${percent(h.day)} sur 24 heures`"
                                />
                            </td>
                            <td
                                class="px-4 text-right font-medium whitespace-nowrap tabular-nums"
                            >
                                {{ percent(h.month) }}
                            </td>
                            <td
                                class="hidden px-4 text-right whitespace-nowrap tabular-nums lg:table-cell"
                            >
                                {{
                                    h.latency === null ? '—' : `${h.latency} ms`
                                }}
                            </td>
                            <td
                                class="hidden pr-5 pl-4 text-right whitespace-nowrap tabular-nums lg:table-cell"
                                :class="
                                    expiring(h) ? 'font-semibold text-warn' : ''
                                "
                            >
                                {{ date(h.certificate) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ul class="divide-y border-t md:hidden">
                <li v-for="h in hosts.data" :key="h.id">
                    <Link
                        :href="`${domainTab(h.domain_id, 'monitoring')}#site-${h.id}`"
                        class="grid gap-3 p-4"
                    >
                        <span class="flex items-start justify-between gap-3">
                            <span class="min-w-0"
                                ><b
                                    class="block font-semibold [overflow-wrap:anywhere]"
                                    >{{ h.fqdn }}</b
                                ><span class="text-xs text-muted-foreground"
                                    >{{ percent(h.month) }} sur 30 jours{{
                                        h.latency ? `, ${h.latency} ms` : ''
                                    }}</span
                                ></span
                            >
                            <StatusTag
                                :value="status(h)"
                                :label="h.enabled ? undefined : 'Non surveillé'"
                            />
                        </span>
                        <UptimeBars
                            :bars="h.bars"
                            :label="`${h.fqdn}, ${percent(h.day)} sur 24 heures`"
                        />
                    </Link>
                </li>
            </ul>
            <Pagination :page="hosts.page" :pages="hosts.pages" />
        </template>
    </Panel>
    <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
        <Panel title="Incidents"><IncidentList :incidents="incidents" /></Panel>
        <Panel title="Maintenances">
            <WindowList :windows="windows" editable />
            <p v-if="!windows.length" class="text-[13px] text-muted-foreground">
                Aucun créneau prévu. Une maintenance suspend les alertes sans
                fausser la disponibilité.
            </p>
        </Panel>
    </div>
    <MaintenanceDialog v-model:open="planning" :domains="domains" />
</template>
