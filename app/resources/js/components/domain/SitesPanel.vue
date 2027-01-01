<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Switch } from '@/components/ui/switch';
import { ago, percent, plural } from '@/lib/format';
import { track } from '@/routes/domains';
import { update } from '@/routes/hosts';
import type { DomainPage, Host } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();
const SHORT = 8;
const all = ref(false);

// Ce qui demande une action passe devant : hors ligne, puis non surveillé.
const rows = computed(() => {
    const rank = (h: Host, status?: string | null) =>
        !h.monitor_enabled ? 1 : status === 'down' ? 0 : 2;

    return props.hosts
        .filter((h) => h.target !== 'none')
        .map((host) => ({
            host,
            state: props.sites?.find((s) => s.id === host.id),
        }))
        .sort(
            (a, b) =>
                rank(a.host, a.state?.status) - rank(b.host, b.state?.status),
        );
});
const shown = computed(() =>
    all.value ? rows.value : rows.value.slice(0, SHORT),
);
const off = computed(() =>
    rows.value.filter((r) => !r.host.monitor_enabled).map((r) => r.host.name),
);

const form = useForm({ sites: [] as string[] });
// Le rafraîchissement périodique ne doit pas défaire une sélection en cours.
watch(
    () => props.untracked.map((u) => u.name).join(),
    () =>
        (form.sites = props.untracked
            .filter((u) => u.suggested)
            .map((u) => u.name)),
    { immediate: true },
);
const toggle = (name: string, on: boolean) =>
    (form.sites = on
        ? [...form.sites, name]
        : form.sites.filter((s) => s !== name));
const submit = () =>
    form.submit(track(props.domain.id), { preserveScroll: true });
const watchAll = () =>
    router.post(
        track(props.domain.id).url,
        { sites: off.value },
        { preserveScroll: true },
    );
const monitor = (h: Host, on: boolean) =>
    router.patch(
        update({ domain: props.domain.id, host: h.id }).url,
        { monitor_enabled: on },
        { preserveScroll: true },
    );
const describe = (r: (typeof rows.value)[number]) =>
    [
        r.host.service_label ?? r.host.address,
        r.host.server ?? (r.host.target === 'external' ? 'Externe' : null),
        r.state?.checked_at ? `contrôlé ${ago(r.state.checked_at)}` : null,
    ]
        .filter(Boolean)
        .join(' · ');
</script>

<template>
    <Panel
        v-if="rows.length || untracked.length"
        title="Sites"
        :text="
            rows.length
                ? `${plural(rows.length, 'site suivi', 'sites suivis')}, ${rows.length - off.length} sous surveillance`
                : 'Aucun site suivi pour l’instant'
        "
    >
        <template v-if="can.own && off.length > 1" #actions>
            <Button variant="outline" size="sm" @click="watchAll"
                >Tout surveiller</Button
            >
        </template>
        <form
            v-if="untracked.length"
            class="mb-5 rounded-md border p-4"
            @submit.prevent="submit"
        >
            <h3 class="text-[13px] font-semibold">
                {{
                    plural(
                        untracked.length,
                        'site trouvé, pas encore suivi',
                        'sites trouvés, pas encore suivis',
                    )
                }}
            </h3>
            <p class="mt-1 text-xs leading-relaxed text-muted-foreground">
                Ceux de tes serveurs sont cochés. Ceux qui viennent seulement de
                la zone DNS sont à vérifier. Rien ne change chez tes
                fournisseurs.
            </p>
            <ul
                class="my-3 max-h-72 divide-y overflow-y-auto"
                aria-label="Sites à suivre"
            >
                <li v-for="u in untracked" :key="u.name">
                    <label class="flex items-center gap-3 py-2.5 text-[13px]">
                        <Checkbox
                            :model-value="form.sites.includes(u.name)"
                            @update:model-value="
                                toggle(u.name, $event === true)
                            "
                        />
                        <span class="min-w-0 flex-1">
                            <span
                                class="block font-medium [overflow-wrap:anywhere]"
                                >{{ u.fqdn }}</span
                            >
                            <span
                                class="block text-xs [overflow-wrap:anywhere] text-muted-foreground"
                                >{{ u.source === 'dns' ? 'Zone DNS · ' : ''
                                }}{{ u.origin }}</span
                            >
                        </span>
                    </label>
                </li>
            </ul>
            <p
                v-if="form.errors.sites"
                role="alert"
                class="mb-3 text-xs text-danger"
            >
                {{ form.errors.sites }}
            </p>
            <Button
                type="submit"
                size="sm"
                :disabled="!form.sites.length || form.processing"
                >{{
                    form.sites.length
                        ? `Suivre et surveiller ${plural(form.sites.length, 'site')}`
                        : 'Suivre et surveiller'
                }}</Button
            >
        </form>
        <Row
            v-for="r in shown"
            :key="r.host.id"
            class="max-sm:[&>div:last-child]:w-full"
            :title="r.host.fqdn"
            :text="describe(r)"
        >
            <span
                v-if="r.host.monitor_enabled && r.state?.uptime != null"
                class="text-[13px] tabular-nums"
                title="Disponibilité sur 30 jours"
                >{{ percent(r.state.uptime) }}</span
            >
            <StatusTag
                :value="
                    r.host.monitor_enabled
                        ? (r.state?.status ?? 'unknown')
                        : 'disabled'
                "
                :label="r.host.monitor_enabled ? undefined : 'Non surveillé'"
                :title="r.state?.error ?? undefined"
            />
            <label
                v-if="can.edit"
                class="ml-auto flex items-center gap-2 text-xs text-muted-foreground pointer-coarse:min-h-11"
            >
                Surveiller
                <Switch
                    :model-value="r.host.monitor_enabled"
                    :aria-label="`Surveiller ${r.host.fqdn}`"
                    @update:model-value="monitor(r.host, $event)"
                />
            </label>
        </Row>
        <Button
            v-if="rows.length > SHORT"
            variant="ghost"
            size="sm"
            class="mt-3"
            :aria-expanded="all"
            @click="all = !all"
            >{{
                all
                    ? 'Réduire la liste'
                    : `Afficher ${rows.length - SHORT > 1 ? `les ${rows.length - SHORT} autres sites` : 'l’autre site'}`
            }}</Button
        >
    </Panel>
</template>
