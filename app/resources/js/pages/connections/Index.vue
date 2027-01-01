<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    Check,
    Cloud,
    Ellipsis,
    Globe,
    HardDrive,
    Mail,
    Minus,
    Pencil,
    Plug,
    RefreshCw,
    Search,
    Server,
    Unplug,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { computed, ref } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import Segmented from '@/components/Segmented.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { confirm, secure } from '@/composables/useDialogs';
import { ago, plural } from '@/lib/format';
import { auto, destroy, store, sync, update } from '@/routes/connections';
import { connect } from '@/routes/google';

type ProviderField = {
    key: string;
    label: string;
    secret?: boolean;
    optional?: boolean;
    type?: string;
    hint?: string;
    placeholder?: string;
};
/** Décrit par le serveur : voir app/Infrastructure/Connectors. */
type Provider = {
    label: string;
    text: string;
    help: string;
    docs: string;
    icon: string;
    many: boolean;
    owner: boolean;
    fields: ProviderField[];
};
type Item = {
    id: number;
    provider: string;
    label: string;
    name: string;
    base_url: string | null;
    fields: Record<string, string>;
    status: string;
    error: string | null;
    synced_at: string | null;
    capabilities: Record<string, { available: boolean; note?: string }>;
    used_by: number;
    has_owner: boolean;
    deploy_hook: string | null;
};
const props = defineProps<{
    connections: Item[];
    providers: Record<string, Provider>;
    capabilities: Record<string, string>;
    auto_sync: boolean;
    environment: {
        resend: boolean;
        google: boolean;
        google_redirect: string;
        purchases: boolean;
    };
}>();

const ICONS: Record<string, LucideIcon> = {
    globe: Globe,
    cloud: Cloud,
    server: Server,
    mail: Mail,
    search: Search,
    storage: HardDrive,
};
const available = computed(() =>
    Object.keys(props.providers).filter(
        (p) =>
            props.providers[p].many ||
            !props.connections.some((c) => c.provider === p),
    ),
);

const provider = ref<string | null>(null);
const editing = ref<Item | null>(null);
const withOwner = ref(false);
const form = useForm({
    provider: '' as string,
    name: '',
    fields: {} as Record<string, string>,
    owner: blankOwner(),
});

function blankOwner() {
    return {
        type: 'individual',
        given: '',
        family: '',
        orgname: '',
        email: '',
        phone: '',
        streetaddr: '',
        zip: '',
        city: '',
        country: 'FR',
    };
}

function open(p: string, item: Item | null = null) {
    if (p === 'google') {
        void secure(() => router.post(connect().url));

        return;
    }

    form.reset();
    form.clearErrors();
    form.owner = blankOwner();
    withOwner.value = false;
    provider.value = p;
    editing.value = item;
    form.provider = p;
    form.name = item?.name ?? props.providers[p].label;
    form.fields = Object.fromEntries(
        props.providers[p].fields.map((f) => [
            f.key,
            f.key === 'base_url'
                ? (item?.base_url ?? '')
                : String(item?.fields[f.key] ?? ''),
        ]),
    );
    form.defaults();
}

/** Les droits manquants se lisent sans ouvrir la liste. */
function allowed(c: (typeof props.connections)[number]): string {
    const all = Object.values(c.capabilities);
    const missing = all.filter((cap) => !cap.available).length;

    return [
        plural(
            all.length - missing,
            'fonction disponible',
            'fonctions disponibles',
        ),
        missing ? plural(missing, 'indisponible') : '',
    ]
        .filter(Boolean)
        .join(', ');
}

const close = () => (provider.value = null);

async function dismiss() {
    if (
        form.isDirty &&
        !(await confirm({
            title: 'Abandonner cette saisie ?',
            text: 'Ce que tu as saisi sera perdu. La connexion n’est pas modifiée.',
            action: 'Abandonner',
        }))
    ) {
        return;
    }

    close();
}

const forget = () =>
    props.providers[form.provider].fields
        .filter((f) => f.secret)
        .forEach((f) => (form.fields[f.key] = ''));
const save = () =>
    secure(() =>
        form
            .transform(({ fields, owner, ...d }) => ({
                ...d,
                ...fields,
                owner: withOwner.value ? owner : undefined,
            }))
            .submit(editing.value ? update(editing.value.id) : store(), {
                preserveScroll: true,
                onSuccess: close,
                // Aucun secret ne reste dans la page après l'envoi réussi.
                onFinish: () => !form.hasErrors && forget(),
            }),
    );
const switching = ref(false);
const setAuto = (enabled: boolean) =>
    router.put(
        auto().url,
        { enabled },
        {
            preserveScroll: true,
            onStart: () => (switching.value = true),
            onFinish: () => (switching.value = false),
        },
    );
const syncing = ref<number | null>(null);
const refresh = (c: Item) =>
    router.post(
        sync(c.id).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (syncing.value = c.id),
            onFinish: () => (syncing.value = null),
        },
    );

async function remove(c: Item) {
    if (
        await confirm({
            title: `Retirer la connexion « ${c.name} » ?`,
            text: `Le secret est effacé d’ici${c.used_by ? ` et ${plural(c.used_by, 'domaine')} ne sera plus synchronisé avec ce compte` : ''}. Rien n’est supprimé chez ${c.label}. Pense à y révoquer la clé.`,
            action: 'Retirer la connexion',
            destructive: true,
        })
    ) {
        await secure(() =>
            router.delete(destroy(c.id).url, { preserveScroll: true }),
        );
    }
}

const subtitle = (c: Item) =>
    [
        c.label,
        c.base_url?.replace('https://', ''),
        `synchronisé ${ago(c.synced_at)}`,
    ]
        .filter(Boolean)
        .join(', ');
/** Le secret enregistré ne part jamais vers une autre adresse. */
const moved = computed(
    () =>
        !!editing.value &&
        'base_url' in form.fields &&
        form.fields.base_url.replace(/\/api\/?$/, '').replace(/\/+$/, '') !==
            editing.value.base_url,
);
const err = (k: string) => (form.errors as Record<string, string>)[k];
</script>

<template>
    <PageHeader
        title="Connexions"
        text="Chaque service est facultatif. Les clés sont chiffrées sur ton serveur et ne reviennent jamais dans cette page."
    />

    <Panel v-if="connections.length" title="Synchronisation automatique">
        <template #actions>
            <Switch
                :model-value="auto_sync"
                :disabled="switching"
                aria-label="Synchronisation automatique"
                @update:model-value="setAuto"
            />
        </template>
        <p class="text-[13px] leading-relaxed text-muted-foreground">
            Chaque heure, DomainPilot retrouve tes nouveaux domaines, les relie
            à leur registrar, à leur zone DNS et à leurs sites. Il lit seulement
            : rien ne change chez tes fournisseurs. Une fiche ou une route que
            tu retires ne revient pas.
        </p>
    </Panel>

    <Panel
        v-for="c in connections"
        :key="c.id"
        :title="c.name"
        :text="subtitle(c)"
    >
        <template #actions>
            <StatusTag :value="c.status" />
            <Button
                variant="outline"
                size="sm"
                :disabled="syncing === c.id"
                :aria-label="`Tester ${c.name}`"
                @click="refresh(c)"
                ><RefreshCw
                    :class="{ 'animate-spin': syncing === c.id }"
                />Tester</Button
            >
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="`Actions pour ${c.name}`"
                        ><Ellipsis
                    /></Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-48">
                    <DropdownMenuItem
                        v-if="providers[c.provider]"
                        @select="open(c.provider, c)"
                        ><Pencil />{{
                            c.provider === 'google'
                                ? 'Autoriser de nouveau'
                                : 'Modifier'
                        }}</DropdownMenuItem
                    >
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" @select="remove(c)"
                        ><Unplug />Retirer</DropdownMenuItem
                    >
                </DropdownMenuContent>
            </DropdownMenu>
        </template>
        <Notice v-if="c.error" tone="danger" class="mb-4">{{ c.error }}</Notice>
        <details
            v-if="Object.keys(c.capabilities).length"
            :open="c.status === 'error'"
        >
            <summary
                class="text-[13px] font-medium pointer-coarse:py-3"
                :aria-label="`${allowed(c)}, ${c.name}`"
            >
                {{ allowed(c) }}
            </summary>
            <ul
                class="mt-4 grid grid-cols-1 gap-x-8 gap-y-3 sm:grid-cols-2 xl:grid-cols-3"
            >
                <li
                    v-for="(cap, k) in c.capabilities"
                    :key="k"
                    class="flex gap-2.5 text-[13px]"
                >
                    <component
                        :is="cap.available ? Check : Minus"
                        class="mt-0.5 size-4 shrink-0"
                        :class="
                            cap.available
                                ? 'text-brand'
                                : 'text-muted-foreground'
                        "
                    />
                    <span class="min-w-0"
                        ><span class="font-medium">{{
                            capabilities[k] ?? k
                        }}</span
                        ><span class="sr-only">{{
                            cap.available ? ' : disponible' : ' : indisponible'
                        }}</span
                        ><span
                            v-if="cap.note"
                            class="block text-xs leading-relaxed text-muted-foreground"
                            >{{ cap.note }}</span
                        ></span
                    >
                </li>
            </ul>
        </details>
        <p v-else class="text-[13px] text-muted-foreground">
            <template v-if="c.status !== 'error'"
                >Droits non vérifiés. Lance un test pour les lire.</template
            >
            <Button
                v-else-if="providers[c.provider] && c.provider !== 'google'"
                variant="outline"
                size="sm"
                @click="open(c.provider, c)"
                ><Pencil />Modifier la connexion</Button
            >
        </p>
        <details v-if="c.deploy_hook" class="mt-5 border-t pt-4">
            <summary class="text-[13px] font-medium pointer-coarse:py-3">
                Webhook de déploiement
            </summary>
            <p class="mt-2 text-xs leading-relaxed text-muted-foreground">
                À coller dans les notifications de ton serveur, type « Custom »
                sur Dokploy ou « Webhook » sur Coolify : un déploiement réussi
                actualise l’aperçu. Cette adresse contient un jeton, garde-la
                privée.
            </p>
            <div
                class="mt-3 flex items-center gap-2 rounded-md bg-muted p-2 pl-3.5"
            >
                <code class="min-w-0 flex-1 font-mono text-xs break-all">{{
                    c.deploy_hook
                }}</code>
                <CopyButton
                    :value="c.deploy_hook"
                    :name="`le webhook de ${c.name}`"
                />
            </div>
        </details>
    </Panel>

    <Panel
        :title="
            connections.length
                ? 'Ajouter une connexion'
                : 'Commence par connecter un service'
        "
        :text="
            connections.length
                ? undefined
                : 'Un seul suffit pour importer tes premiers domaines. Tu peux aussi suivre un domaine sans aucune connexion.'
        "
    >
        <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <li
                v-for="p in available"
                :key="p"
                class="flex flex-col items-start gap-3 rounded-lg border p-4"
            >
                <span class="flex items-center gap-2.5 font-semibold"
                    ><component
                        :is="ICONS[providers[p].icon]"
                        class="size-4.5"
                        stroke-width="1.75"
                    />{{ providers[p].label }}</span
                >
                <p class="flex-1 text-xs leading-relaxed text-muted-foreground">
                    {{ providers[p].text }}
                    <template v-if="p === 'google' && !environment.google"
                        >GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET sont à
                        renseigner sur le serveur. Adresse de retour :
                        <code class="font-mono break-all">{{
                            environment.google_redirect
                        }}</code></template
                    >
                    <template v-if="p === 'resend' && !environment.resend"
                        >RESEND_ADMIN_API_KEY est à renseigner sur le
                        serveur.</template
                    >
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="
                        (p === 'google' && !environment.google) ||
                        (p === 'resend' && !environment.resend)
                    "
                    :aria-label="`Connecter ${providers[p].label}`"
                    @click="open(p)"
                    ><Plug />Connecter</Button
                >
            </li>
        </ul>
    </Panel>

    <Notice v-if="!environment.purchases"
        >Les achats de domaines sont désactivés sur ce serveur. Ils demandent
        DOMAINPILOT_PURCHASES_ENABLED=true et une confirmation à chaque
        commande.</Notice
    >

    <Dialog
        :open="provider !== null"
        @update:open="(on) => !on && void dismiss()"
    >
        <DialogContent v-if="provider" class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle
                    >{{ editing ? 'Modifier' : 'Connecter' }}
                    {{ providers[provider].label }}</DialogTitle
                >
                <DialogDescription class="leading-relaxed">{{
                    providers[provider].help
                }}</DialogDescription>
                <a
                    :href="providers[provider].docs"
                    target="_blank"
                    rel="noreferrer"
                    class="w-fit text-[13px] font-medium underline underline-offset-4"
                    >Documentation {{ providers[provider].label
                    }}<span class="sr-only"> (nouvel onglet)</span></a
                >
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="save">
                <Field
                    v-slot="f"
                    label="Nom de la connexion"
                    :error="form.errors.name"
                >
                    <Input
                        v-bind="f"
                        v-model="form.name"
                        maxlength="60"
                        required
                    />
                </Field>
                <Field
                    v-for="field in providers[provider].fields"
                    :key="field.key"
                    v-slot="f"
                    :label="field.label"
                    :optional="field.optional"
                    :hint="
                        field.secret && moved
                            ? 'L’adresse change : saisis de nouveau ce champ.'
                            : field.secret && editing
                              ? 'Laisse vide pour garder le secret actuel.'
                              : field.hint
                    "
                    :error="err(field.key)"
                >
                    <PasswordInput
                        v-if="field.secret"
                        v-bind="f"
                        v-model="form.fields[field.key]"
                        autocomplete="off"
                        :required="(!editing || moved) && !field.optional"
                    />
                    <Input
                        v-else
                        v-bind="f"
                        v-model="form.fields[field.key]"
                        :type="field.type"
                        :class="{ 'font-mono': !field.type }"
                        :placeholder="field.placeholder"
                        :required="!field.optional"
                    />
                </Field>
                <template v-if="providers[provider].owner">
                    <div v-if="!withOwner" class="text-[13px]">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="withOwner = true"
                            >{{
                                editing?.has_owner
                                    ? 'Remplacer le titulaire'
                                    : 'Ajouter le titulaire des domaines'
                            }}</Button
                        >
                        <p class="mt-2 text-xs text-muted-foreground">
                            {{
                                editing?.has_owner
                                    ? 'Un titulaire est enregistré, chiffré.'
                                    : 'Nécessaire uniquement pour commander un domaine depuis DomainPilot.'
                            }}
                        </p>
                    </div>
                    <fieldset
                        v-else
                        class="grid grid-cols-1 gap-4 border-t pt-4 sm:grid-cols-2"
                    >
                        <legend class="sr-only">Titulaire</legend>
                        <Segmented
                            v-model="form.owner.type"
                            label="Type de titulaire"
                            class="w-fit sm:col-span-2"
                            :options="[
                                { value: 'individual', label: 'Particulier' },
                                { value: 'company', label: 'Société' },
                            ]"
                        />
                        <Field
                            v-if="form.owner.type === 'company'"
                            v-slot="f"
                            label="Société"
                            class="sm:col-span-2"
                            :error="err('owner.orgname')"
                        >
                            <Input
                                v-bind="f"
                                v-model="form.owner.orgname"
                                autocomplete="organization"
                                required
                            />
                        </Field>
                        <Field
                            v-for="[k, l, a, t] in [
                                ['given', 'Prénom', 'given-name', 'text'],
                                ['family', 'Nom', 'family-name', 'text'],
                                ['email', 'Email', 'email', 'email'],
                                ['phone', 'Téléphone', 'tel', 'tel'],
                                [
                                    'streetaddr',
                                    'Adresse',
                                    'street-address',
                                    'text',
                                ],
                                ['zip', 'Code postal', 'postal-code', 'text'],
                                ['city', 'Ville', 'address-level2', 'text'],
                                ['country', 'Pays', 'country', 'text'],
                            ] as const"
                            :key="k"
                            v-slot="f"
                            :label="l"
                            :hint="
                                k === 'phone'
                                    ? 'Format +33.612345678'
                                    : k === 'country'
                                      ? 'Code à deux lettres'
                                      : undefined
                            "
                            :error="err(`owner.${k}`)"
                        >
                            <Input
                                v-bind="f"
                                v-model="form.owner[k]"
                                :type="t"
                                :autocomplete="a"
                                required
                            />
                        </Field>
                    </fieldset>
                </template>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="dismiss"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="form.processing"
                        ><Spinner v-if="form.processing" />Enregistrer et
                        tester</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
