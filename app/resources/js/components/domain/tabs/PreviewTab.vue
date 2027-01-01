<script setup lang="ts">
import { router, usePoll } from '@inertiajs/vue3';
import { Camera, Monitor, RefreshCw, Smartphone } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import CompareSlider from '@/components/domain/CompareSlider.vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Segmented from '@/components/Segmented.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { ago, dateTime, number } from '@/lib/format';
import { capture, update } from '@/routes/hosts';
import { image, reference } from '@/routes/previews';
import type { DomainPage } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();

const hostId = ref(props.previews?.[0]?.host_id);
const format = ref<'desktop' | 'mobile'>('desktop');
const mode = ref<'image' | 'slider' | 'diff'>('image');
const site = computed(() =>
    props.previews?.find((p) => p.host_id === hostId.value),
);
const host = computed(() => props.hosts.find((h) => h.id === hostId.value));
const versions = computed(
    () => site.value?.versions.filter((v) => v.format === format.value) ?? [],
);
const currentId = ref<number>();
const shown = computed(
    () =>
        versions.value.find((v) => v.id === currentId.value) ??
        versions.value[0],
);
const previous = computed(
    () =>
        versions.value[
            versions.value.findIndex((v) => v.id === shown.value?.id) + 1
        ],
);
const size = computed(() =>
    format.value === 'mobile'
        ? { width: 390, height: 844 }
        : { width: 1440, height: 900 },
);
watch([format, hostId, currentId], () => (mode.value = 'image'));

const { start, stop } = usePoll(
    4000,
    { only: ['previews'] },
    { autoStart: false },
);
const waiting = ref(false);

function refresh() {
    if (!site.value) {
        return;
    }

    router.post(
        capture({ domain: props.domain.id, host: site.value.host_id }).url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                currentId.value = undefined;
                waiting.value = true;
                start();
                setTimeout(() => {
                    stop();
                    waiting.value = false;
                }, 45_000);
            },
        },
    );
}

watch(
    () => versions.value[0]?.id,
    () => {
        if (waiting.value) {
            stop();
            waiting.value = false;
        }
    },
);

const error = ref('');
const save = (data: Record<string, boolean | number | string[]>) =>
    host.value &&
    router.patch(
        update({ domain: props.domain.id, host: host.value.id }).url,
        data,
        {
            preserveScroll: true,
            onSuccess: () => (error.value = ''),
            onError: (e) => (error.value = Object.values(e)[0] ?? ''),
        },
    );
</script>

<template>
    <Panel v-if="!previews?.length">
        <EmptyState
            :icon="Camera"
            title="Aucun site associé"
            text="Ajoute une route web pour garder une image à jour de ton site."
        />
    </Panel>
    <template v-else-if="site">
        <Panel>
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <SelectBox
                        v-if="previews.length > 1"
                        v-model="hostId"
                        aria-label="Site"
                        class="w-56"
                        :options="
                            previews.map((p) => ({
                                value: p.host_id,
                                label: p.fqdn,
                            }))
                        "
                    />
                    <Segmented
                        v-model="format"
                        label="Format"
                        :options="[
                            {
                                value: 'desktop',
                                label: 'Ordinateur',
                                icon: Monitor,
                            },
                            {
                                value: 'mobile',
                                label: 'Mobile',
                                icon: Smartphone,
                            },
                        ]"
                    />
                </div>
                <Button
                    v-if="can.edit"
                    variant="outline"
                    :disabled="waiting || !site.eligible"
                    @click="refresh"
                    ><RefreshCw :class="{ 'animate-spin': waiting }" />{{
                        waiting ? 'Capture en cours' : 'Actualiser'
                    }}</Button
                >
            </div>
            <Notice v-if="!site.enabled" class="mb-4"
                >Les captures automatiques sont désactivées pour ce site. Active
                les plus bas pour les reprendre.</Notice
            >
            <Notice
                v-if="site.failure"
                tone="warn"
                title="La dernière capture a échoué"
                class="mb-4"
                >{{ site.failure.reason }} L’image affichée est la dernière
                valide.</Notice
            >

            <template v-if="shown">
                <div
                    class="mb-4 flex flex-wrap items-center justify-between gap-3 text-[13px] text-muted-foreground"
                >
                    <p>
                        Capture du {{ dateTime(shown.captured_at)
                        }}<template v-if="shown.render_ms"
                            >, rendue en
                            {{ number(shown.render_ms / 1000, 1) }} s</template
                        ><template v-if="shown.diff_percent !== null"
                            >, {{ number(shown.diff_percent, 2) }} % de
                            différence avec la précédente</template
                        >
                    </p>
                    <Segmented
                        v-if="previous"
                        v-model="mode"
                        label="Comparaison"
                        :options="[
                            { value: 'image', label: 'Actuelle' },
                            { value: 'slider', label: 'Avant / après' },
                            ...(shown.has_diff
                                ? [
                                      {
                                          value: 'diff' as const,
                                          label: 'Différences',
                                      },
                                  ]
                                : []),
                        ]"
                    />
                </div>
                <div
                    class="mx-auto w-full"
                    :class="format === 'mobile' ? 'max-w-78' : 'max-w-[1000px]'"
                >
                    <CompareSlider
                        v-if="mode === 'slider' && previous"
                        :before="previous.image"
                        :after="shown.image"
                        v-bind="size"
                    />
                    <img
                        v-else
                        :key="mode + shown.id"
                        :src="
                            mode === 'diff'
                                ? image({ preview: shown.id, variant: 'diff' })
                                      .url
                                : shown.image
                        "
                        v-bind="size"
                        :alt="
                            mode === 'diff'
                                ? `Zones modifiées de ${site.fqdn}`
                                : `Capture de ${site.fqdn}`
                        "
                        class="block h-auto w-full rounded-lg border bg-muted"
                    />
                </div>
                <div v-if="versions.length > 1" class="mt-5 border-t pt-5">
                    <h3 class="mb-3 text-sm font-semibold">
                        Versions conservées
                    </h3>
                    <ul class="flex gap-3 overflow-x-auto p-0.5 pb-2">
                        <li v-for="v in versions" :key="v.id" class="shrink-0">
                            <button
                                :aria-pressed="v.id === shown.id"
                                class="block w-32 rounded-md p-1 text-left outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring aria-pressed:bg-mint"
                                @click="currentId = v.id"
                            >
                                <img
                                    :src="v.thumb"
                                    alt=""
                                    loading="lazy"
                                    class="h-19 w-full rounded-sm border object-cover object-top"
                                />
                                <span
                                    class="mt-1.5 block text-xs whitespace-nowrap"
                                    >{{ ago(v.captured_at) }}</span
                                >
                            </button>
                        </li>
                    </ul>
                    <div class="mt-2 flex items-center gap-2">
                        <StatusTag
                            v-if="shown.reference"
                            label="Version de référence"
                            tone="ok"
                        />
                        <Button
                            v-else-if="can.edit"
                            variant="ghost"
                            size="sm"
                            @click="
                                router.post(
                                    reference(shown.id).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            "
                            >Garder comme référence</Button
                        >
                    </div>
                </div>
            </template>
            <EmptyState
                v-else
                :icon="Camera"
                title="Aucune capture pour ce format"
                :text="
                    site.eligible
                        ? 'La première capture se fait en arrière-plan. Tu peux aussi la demander maintenant.'
                        : 'Active les captures pour ce site.'
                "
            />
        </Panel>

        <Panel v-if="can.edit && host" title="Réglages des captures">
            <div class="grid grid-cols-1 items-start gap-4 sm:grid-cols-3">
                <label
                    class="flex items-center justify-between gap-3 text-[13px] font-medium sm:flex-col sm:items-start"
                    >Captures automatiques
                    <Switch
                        :model-value="host.preview_enabled"
                        @update:model-value="save({ preview_enabled: $event })"
                    />
                </label>
                <Field v-slot="f" label="Fréquence">
                    <SelectBox
                        v-bind="f"
                        :model-value="host.preview_interval"
                        :options="[
                            { value: 6, label: 'Toutes les 6 heures' },
                            { value: 12, label: 'Toutes les 12 heures' },
                            { value: 24, label: 'Chaque jour' },
                            { value: 72, label: 'Tous les 3 jours' },
                            { value: 168, label: 'Chaque semaine' },
                        ]"
                        @update:model-value="
                            save({ preview_interval: $event! })
                        "
                    />
                </Field>
                <Field
                    v-slot="f"
                    label="Zones à masquer"
                    optional
                    hint="Sélecteurs CSS séparés par des virgules, pour les données privées."
                    :error="error"
                >
                    <Input
                        v-bind="f"
                        :model-value="(host.preview_masks ?? []).join(', ')"
                        placeholder=".solde, #email"
                        @change="
                            save({
                                preview_masks: (
                                    $event.target as HTMLInputElement
                                ).value
                                    .split(',')
                                    .map((s) => s.trim())
                                    .filter(Boolean),
                            })
                        "
                    />
                </Field>
            </div>
        </Panel>
    </template>
</template>
