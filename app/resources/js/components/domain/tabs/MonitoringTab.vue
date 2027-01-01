<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Activity } from '@lucide/vue';
import { computed, ref } from 'vue';
import IncidentList from '@/components/domain/IncidentList.vue';
import MaintenanceDialog from '@/components/domain/MaintenanceDialog.vue';
import WindowList from '@/components/domain/WindowList.vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import LineChart from '@/components/LineChart.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import UptimeBars from '@/components/UptimeBars.vue';
import { ago, date, number, parse, percent } from '@/lib/format';
import { check, update } from '@/routes/hosts';
import type { DomainPage, Host } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();
const planning = ref(false);
const errors = ref<Record<number, string>>({});

const rows = computed(() =>
    (props.monitoring?.hosts ?? []).flatMap((m) => {
        const host = props.hosts.find((h) => h.id === m.id);

        return host ? [{ ...m, host }] : [];
    }),
);
const save = (
    h: Host,
    data: Record<string, string | number | boolean | null>,
) =>
    router.patch(update({ domain: props.domain.id, host: h.id }).url, data, {
        preserveScroll: true,
        onSuccess: () => delete errors.value[h.id],
        onError: (e) => (errors.value[h.id] = Object.values(e)[0] ?? ''),
    });
const time = (at: string) =>
    parse(at).toLocaleTimeString('fr-FR', {
        hour: '2-digit',
        minute: '2-digit',
    });
</script>

<template>
    <template v-if="monitoring">
        <Panel v-if="!rows.length">
            <EmptyState
                :icon="Activity"
                title="Aucun site à surveiller"
                text="Associe une route web pour mesurer sa disponibilité. L’expiration et le DNS du domaine sont suivis dans tous les cas."
            />
        </Panel>
        <Panel
            v-for="r in rows"
            :id="`site-${r.id}`"
            class="scroll-mt-4"
            :key="r.id"
            :title="r.host.fqdn"
            :text="
                r.last
                    ? `Dernier contrôle ${ago(r.last.checked_at)}${r.last.http_status ? `, réponse ${r.last.http_status}` : ''}${r.last.latency_ms ? ` en ${r.last.latency_ms} ms` : ''}`
                    : 'Aucune mesure pour l’instant'
            "
        >
            <template #actions>
                <StatusTag
                    :value="
                        r.host.monitor_enabled
                            ? (r.last?.status ?? 'unknown')
                            : 'disabled'
                    "
                    :label="
                        r.host.monitor_enabled ? undefined : 'Non surveillé'
                    "
                />
                <Button
                    v-if="can.edit && r.host.monitor_enabled"
                    variant="outline"
                    size="sm"
                    @click="
                        router.post(
                            check({ domain: domain.id, host: r.id }).url,
                            {},
                            { preserveScroll: true },
                        )
                    "
                    >Contrôler</Button
                >
            </template>
            <Notice v-if="r.last?.error" tone="danger" class="mb-5">{{
                r.last.error
            }}</Notice>
            <dl
                class="mb-4 grid grid-cols-1 gap-x-8 gap-y-3 text-[13px] sm:grid-cols-3"
            >
                <div>
                    <dt class="text-xs text-muted-foreground">
                        Disponibilité sur 30 jours
                    </dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums">
                        {{ percent(r.uptime) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">
                        Certificat valide jusqu’au
                    </dt>
                    <dd class="mt-0.5 text-lg font-semibold whitespace-nowrap">
                        {{ date(r.certificate) }}
                    </dd>
                </div>
            </dl>
            <UptimeBars
                tall
                :bars="r.bars"
                :label="`Disponibilité de ${r.host.fqdn} sur 24 heures`"
            />
            <p
                class="mt-1.5 mb-6 flex justify-between text-[11px] text-muted-foreground max-sm:text-[12px]"
            >
                <span>Il y a 24 h</span><span>Maintenant</span>
            </p>
            <LineChart
                v-if="r.latency.length > 1"
                title="Latence"
                :points="
                    r.latency.map((l) => ({ label: time(l.at), value: l.ms }))
                "
                :format="(v) => `${number(v)} ms`"
            />
            <div v-if="can.edit" class="mt-5 border-t pt-4">
                <label
                    class="flex items-center justify-between gap-3 text-[13px] font-medium pointer-coarse:min-h-11"
                    >Surveillance
                    <Switch
                        :model-value="r.host.monitor_enabled"
                        @update:model-value="
                            save(r.host, { monitor_enabled: $event })
                        "
                    />
                </label>
                <details class="mt-2">
                    <summary
                        class="text-[13px] font-medium pointer-coarse:py-3"
                    >
                        Réglages
                        <span class="sr-only">de {{ r.host.fqdn }}</span>
                    </summary>
                    <div
                        class="mt-3 grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <Field v-slot="f" label="Fréquence">
                            <SelectBox
                                v-bind="f"
                                :model-value="r.host.monitor_interval"
                                :options="
                                    [1, 5, 10, 15, 30, 60].map((m) => ({
                                        value: m,
                                        label:
                                            m === 60
                                                ? 'Toutes les heures'
                                                : m === 1
                                                  ? 'Chaque minute'
                                                  : `Toutes les ${m} minutes`,
                                    }))
                                "
                                @update:model-value="
                                    save(r.host, { monitor_interval: $event! })
                                "
                            />
                        </Field>
                        <Field
                            v-slot="f"
                            label="Adresse de santé"
                            optional
                            hint="Par exemple /up. La page d’accueil sinon."
                            :error="errors[r.id]"
                        >
                            <Input
                                v-bind="f"
                                :model-value="r.host.health_path ?? ''"
                                placeholder="/up"
                                @change="
                                    save(r.host, {
                                        health_path:
                                            ($event.target as HTMLInputElement)
                                                .value || null,
                                    })
                                "
                            />
                        </Field>
                    </div>
                </details>
            </div>
        </Panel>

        <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
            <Panel title="Incidents"
                ><IncidentList :incidents="monitoring.incidents"
            /></Panel>
            <Panel title="Maintenance">
                <template v-if="can.edit" #actions>
                    <Button variant="outline" size="sm" @click="planning = true"
                        >Planifier</Button
                    >
                </template>
                <WindowList
                    :windows="monitoring.windows"
                    :domain-id="domain.id"
                    :editable="can.edit"
                />
                <p
                    v-if="!monitoring.windows.length"
                    class="text-[13px] text-muted-foreground"
                >
                    Aucun créneau prévu.
                </p>
            </Panel>
        </div>
        <MaintenanceDialog
            v-model:open="planning"
            :domains="[{ id: domain.id, name: domain.unicode }]"
        />
    </template>
</template>
