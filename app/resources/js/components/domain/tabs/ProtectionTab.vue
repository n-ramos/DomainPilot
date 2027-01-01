<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { RefreshCw, ShieldOff } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import LineChart from '@/components/LineChart.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { confirm, secure } from '@/composables/useDialogs';
import { onceSecret } from '@/lib/flash';
import { number, SERVICES } from '@/lib/format';
import { notifyError } from '@/lib/flash';
import { errorMessage, json } from '@/lib/http';
import { live, purge, setting } from '@/routes/cloudflare';
import * as turnstile from '@/routes/turnstile';
import { edit } from '@/routes/wizard';
import type { DomainPage } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();

type Read<T> = { value?: T; error?: string };
type Live = {
    ssl: Read<string>;
    https: Read<string>;
    dnssec: Read<string>;
    rules: Read<{ description: string; action: string; enabled: boolean }[]>;
    managed: Read<string[]>;
    traffic: Read<
        { date: string; requests: number; cached: number; threats: number }[]
    >;
    cache_level: Read<string>;
    browser_cache_ttl: Read<number>;
};
const cloudflare = computed(
    () => !!props.states.cloudflare || !!props.domain.services?.cloudflare,
);
const data = ref<Live | null>(null);
const error = ref('');
const loading = ref(false);

async function load() {
    loading.value = true;
    error.value = '';

    try {
        data.value = await json<Live>(live(props.domain.id));
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

onMounted(() => cloudflare.value && load());

async function change(
    key: string,
    value: string | number,
    question?: { title: string; text: string },
) {
    if (question && !(await confirm({ ...question, action: 'Appliquer' }))) {
        // Remet l'interrupteur sur la valeur lue chez Cloudflare.
        data.value = data.value && { ...data.value };

        return;
    }

    await secure(() =>
        router.post(
            setting(props.domain.id).url,
            { key, value },
            { preserveScroll: true, onFinish: load },
        ),
    );
}

async function runPurge() {
    if (
        await confirm({
            title: 'Vider tout le cache ?',
            text: 'Les prochaines visites iront jusqu’à ton serveur, le temps que le cache se reconstitue.',
            action: 'Vider le cache',
        })
    ) {
        router.post(purge(props.domain.id).url, {}, { preserveScroll: true });
    }
}

const ACTIONS: Record<string, string> = {
    block: 'Bloquer',
    managed_challenge: 'Vérifier le visiteur',
    js_challenge: 'Vérification JavaScript',
    challenge: 'Captcha',
    skip: 'Laisser passer',
    log: 'Journaliser',
};
const traffic = computed(() => data.value?.traffic.value ?? []);
const total = (key: 'requests' | 'cached' | 'threats') =>
    traffic.value.reduce((sum, d) => sum + d[key], 0);

// --- Turnstile
// La balise fermante est échappée : elle terminerait sinon ce bloc de code.
/* eslint-disable no-useless-escape */
const widget = computed(() => props.states.turnstile);
const sitekey = computed(
    () => widget.value?.data?.sitekey as string | undefined,
);
const path = ref((props.states.turnstile?.data?.page as string) ?? '/');
const snippet = computed(
    () => `<!-- Formulaire -->
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer><\/script>
<div class="cf-turnstile" data-sitekey="${sitekey.value}"></div>

// Laravel : contrôle obligatoire côté serveur
$ok = Http::asForm()->timeout(5)
    ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'secret' => config('services.turnstile.secret'),
        'response' => $request->string('cf-turnstile-response'),
        'remoteip' => $request->ip(),
    ])->json('success') === true;

abort_unless($ok, 422, 'Vérification anti-robot refusée.');`,
);

const reveal = () =>
    secure(async () => {
        try {
            const { secret } = await json<{ secret: string }>(
                turnstile.reveal(props.domain.id),
            );
            onceSecret.value = {
                title: 'Secret Turnstile',
                hint: 'À placer dans l’environnement de ton application, jamais dans une page. L’affichage est noté dans le journal.',
                value: secret,
            };
        } catch (e) {
            notifyError(errorMessage(e));
        }
    });

async function rotate() {
    if (
        await confirm({
            title: 'Renouveler le secret ?',
            text: 'L’ancien secret reste valide deux heures. Mets à jour ton application dans ce délai.',
            action: 'Renouveler',
        })
    ) {
        await secure(() =>
            router.post(
                turnstile.rotate(props.domain.id).url,
                {},
                { preserveScroll: true },
            ),
        );
    }
}

async function remove() {
    if (
        await confirm({
            title: 'Supprimer le widget Turnstile ?',
            text: 'La suppression est définitive chez Cloudflare. Les formulaires qui l’utilisent encore seront bloqués.',
            action: 'Supprimer le widget',
            destructive: true,
            typed: props.domain.unicode,
        })
    ) {
        await secure(() =>
            router.delete(turnstile.destroy(props.domain.id).url, {
                data: { confirm: props.domain.unicode },
                preserveScroll: true,
            }),
        );
    }
}

const verify = () =>
    router.post(
        turnstile.verify(props.domain.id).url,
        { path: path.value },
        { preserveScroll: true },
    );
const wanted = computed(() =>
    (['https_strict', 'waf', 'dnssec', 'turnstile'] as const).map((k) => ({
        key: k,
        ...SERVICES[k],
        on: !!props.domain.services?.[k] || !!props.states[k],
        state: props.states[k],
    })),
);
</script>

<template>
    <Panel title="Protection">
        <template #actions>
            <Button v-if="can.own" as-child variant="outline"
                ><Link :href="edit(domain.id)"
                    >Choisir les services</Link
                ></Button
            >
        </template>
        <Row
            v-for="s in wanted"
            :key="s.key"
            :title="s.label"
            :text="s.state?.message ?? s.hint"
        >
            <StatusTag
                :value="s.on ? (s.state?.state ?? 'pending') : 'disabled'"
                :label="
                    s.key === 'turnstile' &&
                    s.state?.state === 'action_required'
                        ? 'Intégration requise'
                        : undefined
                "
            />
        </Row>
    </Panel>

    <Panel v-if="!cloudflare">
        <EmptyState
            :icon="ShieldOff"
            title="Ce domaine n’utilise pas Cloudflare"
            text="Le WAF, le cache et le HTTPS strict demandent une zone Cloudflare, gratuite. Turnstile fonctionne aussi sans elle."
        />
    </Panel>
    <template v-else>
        <Panel
            title="Réglages Cloudflare"
            text="Lus en direct dans ton compte. Chaque modification est notée dans le journal."
        >
            <template #actions>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Relire chez Cloudflare"
                    :disabled="loading"
                    @click="load"
                    ><RefreshCw :class="{ 'animate-spin': loading }"
                /></Button>
                <Button
                    v-if="can.edit"
                    variant="outline"
                    size="sm"
                    @click="runPurge"
                    >Vider le cache</Button
                >
            </template>
            <Notice v-if="error" tone="danger" title="Lecture impossible">
                {{ error }}
                <button
                    class="ml-1 font-semibold underline underline-offset-4"
                    @click="load"
                >
                    Réessayer
                </button>
            </Notice>
            <div v-else-if="!data" class="grid gap-3">
                <Skeleton v-for="i in 4" :key="i" class="h-12" />
            </div>
            <template v-else>
                <Row
                    title="Chiffrement jusqu’au serveur"
                    :text="
                        data.ssl.error ??
                        'Strict vérifie le certificat de ton serveur. Complet accepte un certificat invalide.'
                    "
                >
                    <SelectBox
                        v-if="data.ssl.value"
                        :model-value="data.ssl.value"
                        aria-label="Mode de chiffrement"
                        class="w-40"
                        :disabled="!can.own"
                        :options="[
                            { value: 'strict', label: 'Strict' },
                            { value: 'full', label: 'Complet' },
                            ...(['strict', 'full'].includes(data.ssl.value)
                                ? []
                                : [
                                      {
                                          value: data.ssl.value,
                                          label:
                                              data.ssl.value === 'flexible'
                                                  ? 'Flexible, non sûr'
                                                  : 'Désactivé',
                                          disabled: true,
                                      },
                                  ]),
                        ]"
                        @update:model-value="change('ssl', $event!)"
                    />
                </Row>
                <Row
                    title="Redirection HTTPS"
                    :text="
                        data.https.error ??
                        'Toutes les visites en HTTP passent en HTTPS.'
                    "
                >
                    <Switch
                        v-if="data.https.value"
                        :model-value="data.https.value === 'on'"
                        aria-label="Redirection HTTPS"
                        :disabled="!can.own"
                        @update:model-value="
                            change(
                                'always_use_https',
                                $event ? 'on' : 'off',
                                $event
                                    ? undefined
                                    : {
                                          title: 'Désactiver la redirection HTTPS ?',
                                          text: 'Le site restera joignable en HTTP, sans chiffrement.',
                                      },
                            )
                        "
                    />
                </Row>
                <Row
                    title="Niveau de cache"
                    :text="
                        data.cache_level.error ??
                        'Cloudflare met en cache les fichiers statiques.'
                    "
                >
                    <SelectBox
                        v-if="data.cache_level.value"
                        :model-value="data.cache_level.value"
                        aria-label="Niveau de cache"
                        class="w-40"
                        :disabled="!can.own"
                        :options="[
                            { value: 'aggressive', label: 'Standard' },
                            {
                                value: 'simplified',
                                label: 'Ignorer les paramètres',
                            },
                            { value: 'basic', label: 'Sans paramètres' },
                        ]"
                        @update:model-value="change('cache_level', $event!)"
                    />
                </Row>
                <Row
                    title="Cache du navigateur"
                    :text="data.browser_cache_ttl.error"
                >
                    <SelectBox
                        v-if="data.browser_cache_ttl.value !== undefined"
                        :model-value="data.browser_cache_ttl.value"
                        aria-label="Durée du cache navigateur"
                        class="w-40"
                        :disabled="!can.own"
                        :options="
                            [
                                { value: 0, label: 'Celle du site' },
                                { value: 1800, label: '30 minutes' },
                                { value: 7200, label: '2 heures' },
                                { value: 14400, label: '4 heures' },
                                { value: 86400, label: '1 jour' },
                            ].concat(
                                [0, 1800, 7200, 14400, 86400].includes(
                                    data.browser_cache_ttl.value,
                                )
                                    ? []
                                    : [
                                          {
                                              value: data.browser_cache_ttl
                                                  .value,
                                              label: `${Math.round(data.browser_cache_ttl.value / 3600)} heures`,
                                          },
                                      ],
                            )
                        "
                        @update:model-value="
                            change('browser_cache_ttl', $event!)
                        "
                    />
                </Row>
            </template>
        </Panel>

        <div
            v-if="data"
            class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2"
        >
            <Panel title="Règles actives">
                <Notice v-if="data.rules.error" tone="warn">{{
                    data.rules.error
                }}</Notice>
                <Row
                    v-for="(r, i) in data.rules.value ?? []"
                    :key="i"
                    :title="r.description"
                    :text="ACTIONS[r.action] ?? r.action"
                >
                    <StatusTag :value="r.enabled ? 'active' : 'disabled'" />
                </Row>
                <Row
                    v-for="name in data.managed.value ?? []"
                    :key="name"
                    :title="name"
                    text="Règles tenues par Cloudflare"
                    ><StatusTag value="active"
                /></Row>
                <p
                    v-if="
                        !data.rules.error &&
                        !data.rules.value?.length &&
                        !data.managed.value?.length
                    "
                    class="text-[13px] text-muted-foreground"
                >
                    Aucune règle sur cette zone.
                </p>
            </Panel>
            <Panel title="Trafic · 7 jours">
                <Notice v-if="data.traffic.error" tone="warn">{{
                    data.traffic.error
                }}</Notice>
                <p
                    v-else-if="!traffic.length"
                    class="text-[13px] text-muted-foreground"
                >
                    Aucune visite proxifiée sur la période.
                </p>
                <template v-else>
                    <LineChart
                        title="Requêtes par jour"
                        :points="
                            traffic.map((t) => ({
                                label:
                                    t.date.slice(8) + '/' + t.date.slice(5, 7),
                                value: t.requests,
                            }))
                        "
                        :format="(v) => number(v)"
                    />
                    <p class="mt-3 text-[13px] text-muted-foreground">
                        {{ number(total('requests')) }} requêtes, dont
                        {{
                            number(
                                (100 * total('cached')) /
                                    Math.max(1, total('requests')),
                            )
                        }}
                        % servies par le cache.
                        {{ number(total('threats')) }} menaces écartées.
                    </p>
                </template>
            </Panel>
        </div>
    </template>

    <Panel
        v-if="sitekey"
        title="Turnstile"
        text="Le widget existe. La protection n’est réelle que si ton application valide chaque envoi côté serveur."
    >
        <Row title="Clé publique">
            <template #detail>
                <code class="font-mono text-xs break-all">{{ sitekey }}</code>
            </template>
            <CopyButton :value="sitekey" name="la clé publique" />
        </Row>
        <Row
            title="Présence sur le site"
            text="Cherche la clé publique dans le HTML d’une page. La validation côté serveur reste à tester avec un vrai envoi."
        >
            <form
                v-if="can.edit"
                class="flex max-w-full gap-2"
                @submit.prevent="verify"
            >
                <Input
                    v-model="path"
                    aria-label="Chemin de la page"
                    class="w-36"
                    placeholder="/contact"
                />
                <Button type="submit" variant="outline">Contrôler</Button>
            </form>
        </Row>
        <div v-if="can.own" class="mt-4 flex flex-wrap gap-2">
            <Button v-if="widget?.has_secret" variant="outline" @click="reveal"
                >Afficher le secret</Button
            >
            <Button variant="outline" @click="rotate"
                >Renouveler le secret</Button
            >
            <Button variant="ghost" class="text-danger" @click="remove"
                >Supprimer</Button
            >
        </div>
        <details class="mt-5 border-t pt-4">
            <summary class="text-[13px] font-medium">
                Exemple d’intégration Laravel
            </summary>
            <div class="mt-3 grid min-w-0 gap-2">
                <pre
                    class="overflow-x-auto rounded-md bg-muted p-3.5 font-mono text-xs leading-relaxed"
                    >{{ snippet }}</pre>
                <div>
                    <CopyButton :value="snippet" label="Copier l’exemple" />
                </div>
            </div>
        </details>
    </Panel>
</template>
