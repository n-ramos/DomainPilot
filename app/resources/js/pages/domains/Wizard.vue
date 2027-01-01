<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    Bookmark,
    Check,
    Globe,
    Plus,
    Search,
    Server,
    ShoppingCart,
    Trash2,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onUnmounted,
    reactive,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Segmented from '@/components/Segmented.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { confirm, secure } from '@/composables/useDialogs';
import { domainTab } from '@/lib/domain';
import {
    dateTime,
    ENVIRONMENTS,
    money,
    PLATFORMS,
    SERVICES,
} from '@/lib/format';
import { errorMessage, HttpError, json } from '@/lib/http';
import { index as connections } from '@/routes/connections';
import { configure, plan as domainPlan, show, store } from '@/routes/domains';
import * as templateRoutes from '@/routes/templates';
import { plan as newPlan, quote } from '@/routes/wizard';
import type { DnsRecord, Platform, Ref, ServiceKey } from '@/types';

type Target = 'none' | 'external' | Platform;
type HostDraft = {
    name: string;
    target: Target;
    connection_id: number | null;
    service_type: string | null;
    service_id: string | null;
    compose_service: string | null;
    port: number | null;
    path: string | null;
    certificate: string | null;
    address: string | null;
    redirect_to: string | null;
    environment: string | null;
};
type Services = Record<ServiceKey, boolean>;
type Profile = {
    id: string;
    label: string;
    hint: string;
    services: Services;
    hosts: string[];
    mail: boolean;
    environment: string;
};
type Offer = {
    registrar_id: number;
    registrar: string;
    provider: string;
    can_purchase: boolean;
    purchase_note: string | null;
    error?: string;
    available?: boolean | null;
    currency?: string;
    first_year?: number | null;
    renewal?: number | null;
    privacy_price?: number | null;
    taxes_included?: boolean;
    premium?: boolean;
    note?: string | null;
    quote_id?: string;
    expires_at?: string;
    cost_3?: number | null;
    cost_5?: number | null;
};
type Plan = {
    steps: {
        key: string;
        label: string;
        detail: string;
        records: DnsRecord[] | null;
    }[];
    issues: { level: 'error' | 'warning'; message: string }[];
    price: {
        amount: number;
        currency: string;
        renewal: number | null;
        taxes_included: boolean;
    } | null;
    hash: string;
    blocked: boolean;
};

const props = defineProps<{
    domain: { id: number; fqdn: string; unicode: string } | null;
    initial: {
        registrar_id: number | null;
        profile: string;
        environment: string;
        project_id: number | null;
        hosts: HostDraft[];
        services: Partial<Services>;
        mail: {
            enabled: boolean;
            fqdn: string | null;
            from_address: string | null;
            from_name: string | null;
        };
        sitemap: string | null;
    } | null;
    profiles: Profile[];
    templates: {
        id: number;
        name: string;
        config: {
            profile: string;
            environment: string;
            services: Partial<Services>;
            hosts: string[];
            mail: boolean;
        };
    }[];
    projects: Ref[];
    registrars: (Ref & {
        provider: string;
        status: string;
        purchase: boolean;
    })[];
    servers: (Ref & {
        provider: Platform;
        status: string;
        synced_at: string | null;
        ip: string | null;
        services: {
            type: string;
            id: string;
            name: string;
            project: string;
            environment: string;
            status: string;
        }[];
    })[];
    connected: {
        cloudflare: boolean;
        resend: boolean;
        google: boolean;
        turnstile: boolean;
    };
    purchasesEnabled: boolean;
}>();

const existing = props.domain;
const STEPS = ['Domaine', 'Routes', 'Services', 'Validation', 'Suivi'];
const step = ref(existing ? 2 : 1);
/** Un nom seul n'a ni route ni service à régler : on passe au récapitulatif. */
const direct = computed(
    () => step.value === 1 && c.profile === 'reserved' && !c.hosts.length,
);
/** On achète souvent un nom seul : ce choix passe alors devant. */
const choices = computed(() =>
    c.mode === 'buy'
        ? [...props.profiles].sort(
              (a, b) =>
                  Number(b.id === 'reserved') - Number(a.id === 'reserved'),
          )
        : props.profiles,
);
const first = existing ? 2 : 1;

const c = reactive({
    mode: 'connect' as 'connect' | 'buy',
    fqdn: existing?.fqdn ?? '',
    registrar_id: props.initial?.registrar_id ?? null,
    registrar_label: '',
    quote_id: null as string | null,
    privacy: true,
    profile: props.initial?.profile ?? '',
    environment: props.initial?.environment ?? 'production',
    project_id: props.initial?.project_id ?? null,
    project_name: '',
    // Ici, `redirect_to` porte le nom court de la route principale.
    hosts: (props.initial?.hosts ?? []).map((h) => ({
        ...h,
        redirect_to:
            h.redirect_to === null
                ? null
                : h.redirect_to === existing?.fqdn
                  ? '@'
                  : h.redirect_to.replace(`.${existing?.fqdn}`, ''),
    })) as HostDraft[],
    services: { ...emptyServices(), ...props.initial?.services } as Services,
    mail: {
        enabled: props.initial?.mail.enabled ?? false,
        fqdn: props.initial?.mail.fqdn ?? '',
        from_address: props.initial?.mail.from_address ?? '',
        from_name: props.initial?.mail.from_name ?? '',
        region: 'eu-west-1',
    },
    sitemap: props.initial?.sitemap ?? '',
});
const errors = ref<Record<string, string>>({});
const failure = ref('');
const busy = ref(false);
const newProject = ref(false);

// --- focus : une étape remplace l'autre, le clavier et le lecteur d'écran doivent suivre
const root = useTemplateRef('root');
const focusOn = (selector: string) =>
    void nextTick(() =>
        root.value?.querySelector<HTMLElement>(selector)?.focus(),
    );
const focusInvalid = () => focusOn('[aria-invalid=true]');
// Une étape rouverte par une erreur mène au champ fautif, sinon au titre.
watch(
    step,
    () =>
        void nextTick(() =>
            (
                root.value?.querySelector<HTMLElement>('[aria-invalid=true]') ??
                root.value?.querySelector<HTMLElement>('[data-etape]')
            )?.focus(),
        ),
);

// --- saisie non enregistrée
const untouched = JSON.stringify(c);
let leaving = false;
const dirty = () => !leaving && JSON.stringify(c) !== untouched;
const warn = (e: BeforeUnloadEvent) => dirty() && e.preventDefault();
window.addEventListener('beforeunload', warn);
const unguard = router.on('before', ({ detail: { visit } }) => {
    if (
        visit.method !== 'get' ||
        visit.prefetch ||
        visit.url.pathname === location.pathname ||
        !dirty()
    ) {
        return;
    }

    void confirm({
        title: 'Quitter l’assistant ?',
        text: 'Tes choix ne sont pas enregistrés. Rien n’a été lancé.',
        action: 'Quitter sans enregistrer',
    }).then((ok) => {
        if (ok) {
            leaving = true;
            router.visit(visit.url);
        }
    });

    return false;
});
onUnmounted(() => {
    unguard();
    window.removeEventListener('beforeunload', warn);
});

function emptyServices(): Services {
    return Object.fromEntries(
        Object.keys(SERVICES).map((k) => [k, false]),
    ) as Services;
}

const ascii = ref(existing?.fqdn ?? '');
const unicode = ref(existing?.unicode ?? '');
const full = (name: string) =>
    name === '@' || !name ? unicode.value : `${name}.${unicode.value}`;

function blankHost(name: string): HostDraft {
    const provider = props.servers[0]?.provider;
    const own = props.servers.filter((s) => s.provider === provider);

    return {
        name,
        target: provider ?? 'none',
        connection_id: own.length === 1 ? own[0].id : null,
        service_type: null,
        service_id: null,
        compose_service: null,
        port: null,
        path: '/',
        certificate: 'letsencrypt',
        address: null,
        redirect_to: null,
        environment: null,
    };
}

function applyPreset(
    id: string,
    preset: {
        services: Partial<Services>;
        hosts: string[];
        mail: boolean;
        environment: string;
    },
) {
    c.profile = id;
    c.environment = preset.environment;
    c.services = { ...emptyServices(), ...preset.services };

    // Un service sans connexion n'est jamais présélectionné : il bloquerait le plan.
    if (!props.connected.cloudflare) {
        for (const k of [
            'cloudflare',
            'https_strict',
            'waf',
            'dnssec',
            'turnstile',
        ] as const) {
            c.services[k] = false;
        }
    }

    if (!props.connected.turnstile) {
        c.services.turnstile = false;
    }

    if (!props.connected.google) {
        c.services.search_console = false;
    }

    c.mail.enabled = preset.mail && props.connected.resend;
    c.hosts = preset.hosts.map((name) => ({
        ...blankHost(name),
        redirect_to: name === 'www' && preset.hosts.includes('@') ? '@' : null,
    }));
}

// --- 1. Domaine
const offers = ref<Offer[]>([]);
const known = ref<number | null>(null);
const checked = ref(false);
watch(
    () => [c.fqdn, c.mode],
    () => {
        checked.value = false;
        offers.value = [];
        known.value = null;
        c.quote_id = null;
    },
);
const offer = computed(() =>
    offers.value.find((o) => o.quote_id && o.quote_id === c.quote_id),
);
const alternatives = computed(
    () =>
        !!offers.value.length &&
        offers.value.every((o) => o.available === false),
);

async function verify(): Promise<boolean> {
    if (existing) {
        return true;
    }

    const pressed = document.activeElement as HTMLElement | null;
    busy.value = true;
    errors.value = {};
    failure.value = '';

    try {
        const r = await json<{
            fqdn: string;
            unicode: string;
            known: number | null;
            offers: Offer[];
        }>(quote(), { fqdn: c.fqdn, buy: c.mode === 'buy' });
        ascii.value = r.fqdn;
        unicode.value = r.unicode;
        known.value = r.known;
        offers.value = r.offers;
        checked.value = true;

        return r.known === null;
    } catch (e) {
        capture(e);

        return false;
    } finally {
        busy.value = false;
        // Désactivé pendant la vérification, le bouton a perdu le focus.
        void nextTick(
            () => document.activeElement === document.body && pressed?.focus(),
        );
    }
}

function choose(o: Offer) {
    c.registrar_id = o.registrar_id;
    c.quote_id = o.quote_id ?? null;
}

function capture(e: unknown) {
    errors.value = e instanceof HttpError ? e.errors : {};
    failure.value = errorMessage(e);
    focusInvalid();
}

// --- 2. Routes
const services = (h: HostDraft) =>
    props.servers.find((s) => s.id === h.connection_id)?.services ?? [];
const serviceKey = (h: HostDraft) =>
    h.service_id ? `${h.service_type}:${h.service_id}` : '';

function pickService(h: HostDraft, key: string | undefined) {
    const [type, ...rest] = (key ?? '').split(':');
    h.service_type = type || null;
    h.service_id = rest.join(':') || null;
}

const serversOf = (h: HostDraft) =>
    props.servers.filter((s) => s.provider === h.target);

/** Le serveur et l'application choisis ne valent que pour leur plateforme. */
function retarget(h: HostDraft, target: Target) {
    h.target = target;
    const own = serversOf(h);
    h.connection_id = own.length === 1 ? own[0].id : null;
    pickService(h, '');

    if (target === 'coolify' && h.certificate === 'custom') {
        h.certificate = 'letsencrypt';
    }
}

const add = () => c.hosts.push(blankHost(c.hosts.length ? '' : '@'));
/** Les routes déjà en place passent en premier. L'assistant n'en retire aucune : elles se détachent depuis la fiche. */
const kept = (i: number) => i < (props.initial?.hosts.length ?? 0);

function removeHost(i: number) {
    c.hosts.splice(i, 1);
    focusOn('[data-ajouter-route]');
}
const hostError = (i: number, field: string) =>
    errors.value[`hosts.${i}.${field}`];
const mains = (i: number) =>
    c.hosts.filter((h, j) => j !== i && h.name && !h.redirect_to);
const TARGETS = computed(() => [
    ...[...new Set(props.servers.map((s) => s.provider))].map((p) => ({
        value: p as Target,
        label: PLATFORMS[p],
        icon: Server,
    })),
    { value: 'external' as Target, label: 'Ailleurs', icon: Globe },
    { value: 'none' as Target, label: 'Plus tard' },
]);

/** Un alias sert la même application que son nom principal, lu à l'envoi : la route principale peut changer après lui. */
function served(h: HostDraft): HostDraft {
    const main = h.redirect_to && c.hosts.find((x) => x.name === h.redirect_to);

    return main
        ? {
              ...main,
              name: h.name,
              environment: h.environment,
              redirect_to: h.redirect_to,
          }
        : h;
}

// --- 3. Services
const REQUIRES: Partial<Record<ServiceKey, ServiceKey>> = {
    https_strict: 'cloudflare',
    waf: 'cloudflare',
};
const publicSite = computed(
    () =>
        c.environment === 'production' &&
        !['api', 'private', 'staging', 'reserved'].includes(c.profile),
);

function blocked(k: ServiceKey): string | null {
    if (
        ['cloudflare', 'https_strict', 'waf'].includes(k) &&
        !props.connected.cloudflare
    ) {
        return 'Cloudflare n’est pas connecté.';
    }

    if (k === 'turnstile' && !props.connected.turnstile) {
        return 'Il faut un jeton Cloudflare avec l’accès à Turnstile.';
    }

    const parent = REQUIRES[k];

    if (parent && !c.services[parent]) {
        return 'Demande une zone Cloudflare.';
    }

    if (k === 'search_console') {
        if (!publicSite.value) {
            return 'Réservé à un site public en production.';
        }

        if (!props.connected.google) {
            return 'Google n’est pas connecté.';
        }
    }

    if (['monitoring', 'preview'].includes(k) && !c.hosts.length) {
        return 'Demande au moins une route.';
    }

    return null;
}

const GROUPS: { title: string; keys: ServiceKey[] }[] = [
    {
        title: 'DNS et protection',
        keys: ['cloudflare', 'https_strict', 'waf', 'dnssec', 'turnstile'],
    },
    {
        title: 'Suivi',
        keys: ['monitoring', 'alerts', 'preview', 'search_console'],
    },
];
const sitemapExample = computed(() => `https://${ascii.value}/sitemap.xml`);
const chosen = computed(
    () =>
        Object.fromEntries(
            (Object.keys(SERVICES) as ServiceKey[]).map((k) => [
                k,
                c.services[k] && !blocked(k),
            ]),
        ) as Services,
);

// --- 4. Validation
const plan = ref<Plan | null>(null);
const confirmName = ref('');
const confirmRenewal = ref(false);
const templateName = ref('');
const saving = ref(false);

const payload = () => ({
    ...c,
    fqdn: ascii.value,
    services: chosen.value,
    mail: {
        ...c.mail,
        fqdn: c.mail.fqdn || ascii.value,
        from_address:
            c.mail.from_address || `noreply@${c.mail.fqdn || ascii.value}`,
        enabled: c.mail.enabled && props.connected.resend,
    },
    sitemap: chosen.value.search_console ? c.sitemap || null : null,
    project_name: newProject.value ? c.project_name : null,
    project_id: newProject.value ? null : c.project_id,
    hosts: c.hosts.map(served).map((h) => ({
        ...h,
        redirect_to: h.redirect_to
            ? h.redirect_to === '@'
                ? ascii.value
                : `${h.redirect_to}.${ascii.value}`
            : null,
        environment: h.environment ?? c.environment,
    })),
});

/** L'étape à rouvrir pour corriger la première erreur renvoyée. */
function stepOf(keys: string[]): number {
    if (keys.some((k) => k.startsWith('hosts'))) {
        return 2;
    }

    if (keys.some((k) => /^(mail|services|sitemap)/.test(k))) {
        return 3;
    }

    return keys.some((k) => /^(fqdn|registrar|quote|profile|project)/.test(k))
        ? existing
            ? 2
            : 1
        : 4;
}

async function buildPlan() {
    busy.value = true;
    errors.value = {};
    failure.value = '';
    plan.value = null;
    step.value = 4;

    try {
        plan.value = await json<Plan>(
            existing ? domainPlan(existing.id) : newPlan(),
            payload(),
        );
    } catch (e) {
        capture(e);
        const keys = Object.keys(errors.value);

        if (keys.length) {
            step.value = stepOf(keys);
        }
    } finally {
        busy.value = false;
    }
}

const canLaunch = computed(
    () =>
        !!plan.value &&
        !plan.value.blocked &&
        !busy.value &&
        (!plan.value.price ||
            (confirmName.value.trim().toLowerCase() === ascii.value &&
                confirmRenewal.value)),
);

const blocker = computed(() => {
    if (!plan.value || busy.value) {
        return '';
    }

    if (plan.value.blocked) {
        return 'Corrige les points signalés plus haut pour continuer.';
    }

    if (
        plan.value.price &&
        confirmName.value.trim().toLowerCase() !== ascii.value
    ) {
        return `Saisis « ${ascii.value} » pour pouvoir commander.`;
    }

    return plan.value.price && !confirmRenewal.value
        ? 'Accepte le prix et le renouvellement pour pouvoir commander.'
        : '';
});

async function launch() {
    if (!plan.value || !canLaunch.value) {
        return;
    }

    const route = existing ? configure(existing.id) : store();
    const data = {
        ...payload(),
        plan_hash: plan.value.hash,
        confirm_fqdn:
            c.mode === 'buy'
                ? plan.value.price
                    ? confirmName.value.trim().toLowerCase()
                    : ascii.value
                : undefined,
        confirm_renewal: c.mode === 'buy' ? true : undefined,
    };

    await secure(() => {
        busy.value = true;
        leaving = true;
        router.visit(route.url, {
            method: route.method,
            data: data as never,
            preserveState: 'errors',
            preserveScroll: 'errors',
            onError: (e) => {
                leaving = false;
                errors.value = e;
                failure.value = Object.values(e)[0] ?? '';
                plan.value = null;
                step.value = stepOf(Object.keys(e));
                focusInvalid();
            },
            onFinish: (visit) => {
                busy.value = false;
                leaving = visit.completed && leaving;
            },
        });
    });
}

async function next() {
    failure.value = '';

    if (step.value === 1) {
        if (!c.profile) {
            errors.value = { profile: 'Choisis un type de projet.' };
            focusOn('[name=profil]');

            return;
        }

        if (!checked.value && !(await verify())) {
            return;
        }

        if (known.value !== null) {
            return;
        }

        if (c.mode === 'buy' && props.registrars.length && !offer.value) {
            failure.value = offers.value.some((o) => o.available)
                ? 'Choisis une offre pour continuer.'
                : 'Aucun registrar connecté ne propose ce nom. Essaies-en un autre.';

            return;
        }
    }

    errors.value = {};

    if (step.value === 3 || direct.value) {
        await buildPlan();

        return;
    }

    step.value++;
}

const previous = () => {
    failure.value = '';
    step.value--;
};
const saveTemplate = () =>
    router.post(
        templateRoutes.store().url,
        {
            name: templateName.value,
            config: {
                profile: c.profile,
                environment: c.environment,
                services: chosen.value,
                hosts: c.hosts.map((h) => h.name),
                mail: c.mail.enabled,
            },
        },
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                templateName.value = '';
                saving.value = false;
            },
        },
    );

async function removeTemplate(t: { id: number; name: string }) {
    if (
        await confirm({
            title: `Supprimer le modèle « ${t.name} » ?`,
            text: 'Les domaines créés avec ce modèle ne changent pas.',
            action: 'Supprimer le modèle',
            destructive: true,
        })
    ) {
        router.delete(templateRoutes.destroy(t.id).url, {
            preserveState: true,
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <div ref="root" class="mx-auto flex w-full max-w-[780px] flex-col gap-5">
        <PageHeader
            :title="existing ? `Configurer ${unicode}` : 'Ajouter un domaine'"
            :text="
                existing
                    ? 'Active ou retire des services. Les ressources existantes chez tes fournisseurs sont conservées.'
                    : 'Du nom seul au projet complet : chaque service est facultatif et modifiable plus tard.'
            "
        />

        <ol class="grid grid-cols-5 gap-1.5" aria-label="Étapes">
            <li
                v-for="(label, i) in STEPS"
                :key="label"
                :aria-current="step === i + 1 ? 'step' : undefined"
                class="border-t-[3px] pt-2 text-xs whitespace-nowrap max-sm:text-[12px]"
                :class="
                    step >= i + 1
                        ? 'border-primary font-semibold text-brand'
                        : 'border-border text-muted-foreground'
                "
            >
                {{ i + 1
                }}<span :class="step === i + 1 ? '' : 'max-sm:sr-only'">
                    · {{ label }}</span
                >
            </li>
        </ol>

        <p
            v-if="STEPS[step]"
            class="-mt-3 text-xs text-muted-foreground sm:hidden"
        >
            Ensuite : {{ direct ? STEPS[3] : STEPS[step] }}
        </p>

        <Notice v-if="failure" tone="danger">{{ failure }}</Notice>

        <!-- 1 · Domaine -->
        <form
            v-if="step === 1"
            class="grid grid-cols-1 gap-6 panel p-4 sm:p-6"
            @submit.prevent="next"
        >
            <Segmented
                v-model="c.mode"
                label="Origine du domaine"
                class="w-fit"
                :options="[
                    { value: 'connect', label: 'Connecter', icon: Globe },
                    { value: 'buy', label: 'Acheter', icon: ShoppingCart },
                ]"
            />
            <div class="grid gap-3">
                <div class="flex items-start gap-2">
                    <Field
                        v-slot="f"
                        label="Nom de domaine"
                        class="min-w-0 flex-1"
                        :error="errors.fqdn"
                    >
                        <Input
                            v-bind="f"
                            v-model="c.fqdn"
                            v-focus
                            placeholder="exemple.fr"
                            autocapitalize="off"
                            autocomplete="off"
                            spellcheck="false"
                            inputmode="url"
                            required
                        />
                    </Field>
                    <Button
                        v-if="c.mode === 'buy'"
                        type="button"
                        variant="outline"
                        class="mt-6.5"
                        :disabled="!c.fqdn || busy"
                        @click="verify"
                        ><Spinner v-if="busy" /><Search
                            v-else
                        />Vérifier</Button
                    >
                </div>
                <Notice v-if="known !== null" tone="warn" role="alert"
                    >{{ unicode }} est déjà suivi.
                    <Link
                        :href="show(known)"
                        class="font-semibold underline underline-offset-4"
                        >Ouvrir sa fiche</Link
                    ></Notice
                >
                <template v-if="c.mode === 'buy'">
                    <Notice v-if="!registrars.length" tone="warn"
                        >Aucun registrar connecté : prix et disponibilité ne
                        peuvent pas être vérifiés ici. Tu peux
                        <Link
                            :href="connections()"
                            class="font-semibold underline underline-offset-4"
                            >en connecter un</Link
                        >, ou continuer : DomainPilot attendra que tu aies
                        acheté le nom toi-même.</Notice
                    >
                    <Notice v-if="!purchasesEnabled && registrars.length"
                        >Les commandes sont désactivées sur ce serveur. L’étape
                        d’achat te demandera de commander chez ton registrar,
                        puis la suite reprendra.</Notice
                    >
                    <Notice v-if="alternatives" tone="warn"
                        >{{ unicode }} n’est pas disponible. Essaie une autre
                        extension ou une variante du nom.</Notice
                    >
                    <ul
                        v-if="offers.length"
                        class="grid gap-2.5"
                        aria-label="Offres des registrars"
                    >
                        <li
                            v-for="o in offers"
                            :key="o.registrar_id"
                            class="rounded-lg border p-4"
                            :class="
                                o.quote_id && o.quote_id === c.quote_id
                                    ? 'border-primary bg-mint/40'
                                    : ''
                            "
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-3"
                            >
                                <div class="flex items-center gap-2.5">
                                    <b class="font-semibold">{{
                                        o.registrar
                                    }}</b>
                                    <StatusTag
                                        v-bind="
                                            o.error
                                                ? {
                                                      label: 'Non vérifié',
                                                      tone: 'warn' as const,
                                                  }
                                                : o.available
                                                  ? {
                                                        label: 'Disponible',
                                                        tone: 'ok' as const,
                                                    }
                                                  : o.available === false
                                                    ? {
                                                          label: 'Déjà pris',
                                                          tone: 'off' as const,
                                                      }
                                                    : {
                                                          label: 'Non confirmé',
                                                          tone: 'warn' as const,
                                                      }
                                        "
                                    />
                                    <StatusTag
                                        v-if="o.premium"
                                        label="Tarif premium"
                                        tone="warn"
                                    />
                                </div>
                                <Button
                                    v-if="o.available"
                                    type="button"
                                    :variant="
                                        o.quote_id === c.quote_id
                                            ? 'default'
                                            : 'outline'
                                    "
                                    size="sm"
                                    :aria-pressed="o.quote_id === c.quote_id"
                                    @click="choose(o)"
                                    ><Check
                                        v-if="o.quote_id === c.quote_id"
                                    />{{
                                        o.quote_id === c.quote_id
                                            ? 'Choisi'
                                            : 'Choisir'
                                    }}</Button
                                >
                            </div>
                            <p
                                v-if="o.error"
                                class="mt-2 text-[13px] text-muted-foreground"
                            >
                                {{ o.error }}
                            </p>
                            <dl
                                v-if="o.available"
                                class="mt-3.5 grid grid-cols-2 gap-x-4 gap-y-3 text-[13px] sm:grid-cols-5"
                            >
                                <div
                                    v-for="[k, v] in [
                                        ['Première année', o.first_year],
                                        ['Renouvellement', o.renewal],
                                        ['Masquage WHOIS', o.privacy_price],
                                        ['Sur 3 ans', o.cost_3],
                                        ['Sur 5 ans', o.cost_5],
                                    ] as [string, number | null][]"
                                    :key="k"
                                >
                                    <dt class="text-xs text-muted-foreground">
                                        {{ k }}
                                    </dt>
                                    <dd
                                        class="mt-0.5 font-semibold whitespace-nowrap tabular-nums"
                                    >
                                        {{
                                            v === 0 && k === 'Masquage WHOIS'
                                                ? 'Inclus'
                                                : v === null || v === undefined
                                                  ? 'Inconnu'
                                                  : money(v, o.currency)
                                        }}
                                    </dd>
                                </div>
                            </dl>
                            <p
                                v-if="o.available"
                                class="mt-3 text-xs leading-relaxed text-muted-foreground"
                            >
                                Prix
                                {{ o.taxes_included ? 'TTC' : 'hors taxes' }},
                                relevé à l’instant et valable jusqu’à
                                {{ dateTime(o.expires_at) }}.
                                {{ o.note }}
                                {{
                                    o.can_purchase
                                        ? o.purchase_note
                                        : 'Commande à passer chez le registrar : la suite reprendra ensuite.'
                                }}
                            </p>
                        </li>
                    </ul>
                </template>
                <Field
                    v-else-if="registrars.length"
                    v-slot="f"
                    label="Registrar"
                    hint="Sert à lire l’expiration et à changer les serveurs de noms."
                >
                    <SelectBox
                        v-bind="f"
                        v-model="c.registrar_id"
                        :options="[
                            { value: null, label: 'Autre registrar' },
                            ...registrars.map((r) => ({
                                value: r.id,
                                label: r.name,
                            })),
                        ]"
                    />
                </Field>
                <Field
                    v-if="c.mode === 'connect' && !c.registrar_id"
                    v-slot="f"
                    label="Nom du registrar"
                    optional
                >
                    <Input
                        v-bind="f"
                        v-model="c.registrar_label"
                        maxlength="80"
                    />
                </Field>
            </div>

            <fieldset class="min-w-0">
                <legend class="mb-3 text-sm font-semibold">
                    Type de projet
                </legend>
                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <label
                        v-for="p in choices"
                        :key="p.id"
                        class="relative cursor-pointer rounded-lg border p-3.5 hover:bg-accent/60 has-checked:border-primary has-checked:bg-mint/40 has-focus-visible:ring-2 has-focus-visible:ring-ring"
                    >
                        <input
                            type="radio"
                            name="profil"
                            :value="p.id"
                            :checked="c.profile === p.id"
                            :aria-describedby="
                                errors.profile ? 'profil-erreur' : undefined
                            "
                            class="absolute inset-0 cursor-pointer opacity-0"
                            @change="applyPreset(p.id, p)"
                        />
                        <b class="block text-[13px] font-semibold">{{
                            p.label
                        }}</b>
                        <span class="text-xs text-muted-foreground">{{
                            p.hint
                        }}</span>
                    </label>
                </div>
                <p
                    v-if="errors.profile"
                    id="profil-erreur"
                    role="alert"
                    class="mt-2 text-xs font-medium text-danger"
                >
                    {{ errors.profile }}
                </p>
                <div v-if="templates.length" class="mt-4">
                    <p class="mb-2 text-[13px] font-medium">Mes modèles</p>
                    <ul class="flex flex-wrap gap-2">
                        <li
                            v-for="t in templates"
                            :key="t.id"
                            class="flex items-center rounded-md border"
                        >
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="applyPreset(t.config.profile, t.config)"
                                ><Bookmark />{{ t.name }}</Button
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                :aria-label="`Supprimer le modèle ${t.name}`"
                                @click="removeTemplate(t)"
                                ><X
                            /></Button>
                        </li>
                    </ul>
                </div>
            </fieldset>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field v-slot="f" label="Projet" optional>
                    <div class="grid gap-2">
                        <SelectBox
                            v-if="!newProject"
                            v-bind="f"
                            v-model="c.project_id"
                            :options="[
                                { value: null, label: 'Aucun projet' },
                                ...projects.map((p) => ({
                                    value: p.id,
                                    label: p.name,
                                })),
                            ]"
                        />
                        <Input
                            v-else
                            v-bind="f"
                            v-model="c.project_name"
                            placeholder="Nom du nouveau projet"
                            maxlength="80"
                        />
                        <button
                            type="button"
                            class="tap w-fit text-xs font-medium text-brand underline-offset-4 hover:underline"
                            @click="newProject = !newProject"
                        >
                            {{
                                newProject
                                    ? 'Choisir un projet existant'
                                    : 'Créer un projet'
                            }}
                        </button>
                    </div>
                </Field>
                <Field v-slot="f" label="Environnement">
                    <SelectBox
                        v-bind="f"
                        v-model="c.environment"
                        :options="
                            Object.entries(ENVIRONMENTS).map(
                                ([value, label]) => ({ value, label }),
                            )
                        "
                    />
                </Field>
            </div>
            <div class="flex justify-end border-t pt-5">
                <Button type="submit" :disabled="busy"
                    ><Spinner v-if="busy" />Continuer</Button
                >
            </div>
        </form>

        <!-- 2 · Routes -->
        <form
            v-else-if="step === 2"
            class="grid grid-cols-1 gap-5 panel p-4 sm:p-6"
            @submit.prevent="next"
        >
            <div>
                <h2
                    data-etape
                    tabindex="-1"
                    class="text-[17px] font-semibold outline-none"
                >
                    Routes de {{ unicode }}
                </h2>
                <p class="mt-1 text-[13px] text-muted-foreground">
                    Chaque nom peut pointer vers une application, un serveur ou
                    un hébergeur différent. Aucune route n’est obligatoire.
                </p>
            </div>
            <Notice v-if="!servers.length"
                >Aucun serveur connecté. Tu peux indiquer une adresse externe,
                ou associer une application plus tard.</Notice
            >
            <ul v-if="c.hosts.length" class="grid gap-3">
                <li
                    v-for="(h, i) in c.hosts"
                    :key="i"
                    class="grid gap-4 rounded-lg border p-4"
                >
                    <div class="flex items-start gap-2">
                        <Field
                            v-slot="f"
                            label="Nom"
                            class="min-w-0 flex-1"
                            :hint="`Adresse : ${full(h.name)}`"
                            :error="hostError(i, 'name')"
                        >
                            <Input
                                v-bind="f"
                                v-model="h.name"
                                class="font-mono"
                                placeholder="app"
                                :readonly="kept(i)"
                                autocapitalize="off"
                                autocomplete="off"
                                spellcheck="false"
                                required
                            />
                        </Field>
                        <Button
                            v-if="existing && kept(i)"
                            as-child
                            variant="ghost"
                            size="sm"
                            class="mt-6.5"
                            ><Link
                                :href="domainTab(existing.id, 'routes')"
                                :aria-label="`Détacher ${full(h.name)} depuis sa fiche`"
                                >Détacher</Link
                            ></Button
                        >
                        <Button
                            v-else
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="mt-6.5"
                            :aria-label="`Retirer ${full(h.name)}`"
                            @click="removeHost(i)"
                            ><Trash2
                        /></Button>
                    </div>
                    <Field
                        v-if="mains(i).length"
                        v-slot="f"
                        label="Rôle"
                        hint="Un alias sert la même application. La redirection vers le nom principal reste à faire par l’application."
                    >
                        <SelectBox
                            v-bind="f"
                            :model-value="h.redirect_to ?? ''"
                            :options="[
                                { value: '', label: 'Route indépendante' },
                                ...mains(i).map((m) => ({
                                    value: m.name,
                                    label: `Alias de ${full(m.name)}`,
                                })),
                            ]"
                            @update:model-value="h.redirect_to = $event || null"
                        />
                    </Field>
                    <template v-if="!h.redirect_to">
                        <Segmented
                            :model-value="h.target"
                            :label="`Destination de ${full(h.name)} (${i + 1})`"
                            class="w-fit"
                            :options="TARGETS"
                            @update:model-value="retarget(h, $event as Target)"
                        />
                        <div
                            v-if="h.target in PLATFORMS"
                            class="grid grid-cols-1 gap-4 sm:grid-cols-2"
                        >
                            <Field
                                v-slot="f"
                                label="Serveur"
                                :error="hostError(i, 'connection_id')"
                            >
                                <SelectBox
                                    v-bind="f"
                                    v-model="h.connection_id"
                                    :options="[
                                        {
                                            value: null,
                                            label: 'Choisir un serveur',
                                            disabled: true,
                                        },
                                        ...serversOf(h).map((s) => ({
                                            value: s.id,
                                            label: s.name,
                                        })),
                                    ]"
                                    @change="pickService(h, '')"
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Application"
                                :error="hostError(i, 'service_id')"
                            >
                                <SelectBox
                                    v-bind="f"
                                    :model-value="serviceKey(h)"
                                    :disabled="!h.connection_id"
                                    :options="[
                                        {
                                            value: '',
                                            label: services(h).length
                                                ? 'Choisir une application'
                                                : 'Aucune application lue',
                                            disabled: true,
                                        },
                                        ...services(h).map((s) => ({
                                            value: `${s.type}:${s.id}`,
                                            label: `${s.project} / ${s.environment} / ${s.name}`,
                                        })),
                                    ]"
                                    @update:model-value="pickService(h, $event)"
                                />
                            </Field>
                            <Field
                                v-if="h.service_type === 'compose'"
                                v-slot="f"
                                label="Service Compose"
                                hint="Le nom du service dans le fichier Compose."
                                :error="hostError(i, 'compose_service')"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="h.compose_service as string"
                                    class="font-mono"
                                    required
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Port"
                                hint="Celui que l’application écoute."
                                :error="hostError(i, 'port')"
                            >
                                <Input
                                    v-bind="f"
                                    :model-value="h.port ?? ''"
                                    type="number"
                                    min="1"
                                    max="65535"
                                    placeholder="80"
                                    @update:model-value="
                                        h.port = $event ? Number($event) : null
                                    "
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Chemin"
                                :error="hostError(i, 'path')"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="h.path as string"
                                    class="font-mono"
                                    placeholder="/"
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Certificat"
                                :error="hostError(i, 'certificate')"
                            >
                                <SelectBox
                                    v-bind="f"
                                    v-model="h.certificate"
                                    :options="[
                                        {
                                            value: 'letsencrypt',
                                            label: 'Let’s Encrypt',
                                        },
                                        ...(h.target === 'coolify'
                                            ? []
                                            : [
                                                  {
                                                      value: 'custom',
                                                      label: 'Certificat personnalisé',
                                                  },
                                              ]),
                                        { value: 'none', label: 'Aucun' },
                                    ]"
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Adresse IP publique"
                                optional
                                hint="À renseigner si le serveur ne la communique pas."
                                :error="hostError(i, 'address')"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="h.address as string"
                                    class="font-mono"
                                    :placeholder="
                                        servers.find(
                                            (s) => s.id === h.connection_id,
                                        )?.ip ?? '203.0.113.10'
                                    "
                                />
                            </Field>
                        </div>
                        <Field
                            v-else-if="h.target === 'external'"
                            v-slot="f"
                            label="Adresse IP ou nom cible"
                            hint="Une adresse IP crée une entrée A ou AAAA, un nom crée un CNAME."
                            :error="hostError(i, 'address')"
                        >
                            <Input
                                v-bind="f"
                                v-model="h.address as string"
                                class="font-mono"
                                placeholder="203.0.113.10"
                                autocapitalize="off"
                                required
                            />
                        </Field>
                    </template>
                </li>
            </ul>
            <p
                v-else
                class="rounded-md bg-muted p-3.5 text-[13px] text-muted-foreground"
            >
                Aucune route : le domaine sera réservé et suivi, sans site.
            </p>
            <Button
                type="button"
                variant="outline"
                class="w-fit"
                data-ajouter-route
                @click="add"
                ><Plus />Ajouter une route</Button
            >
            <div class="flex justify-between border-t pt-5">
                <Button
                    v-if="step > first"
                    type="button"
                    variant="outline"
                    @click="previous"
                    >Retour</Button
                >
                <Button v-else-if="existing" as-child variant="outline"
                    ><Link :href="show(existing.id)">Annuler</Link></Button
                >
                <Button type="submit">Continuer</Button>
            </div>
        </form>

        <!-- 3 · Services -->
        <form
            v-else-if="step === 3"
            class="grid grid-cols-1 gap-7 panel p-4 sm:p-6"
            @submit.prevent="next"
        >
            <h2 data-etape tabindex="-1" class="sr-only">
                Services de {{ unicode }}
            </h2>
            <fieldset v-for="g in GROUPS" :key="g.title" class="min-w-0">
                <legend class="mb-1 text-[17px] font-semibold">
                    {{ g.title }}
                </legend>
                <div class="divide-y">
                    <label
                        v-for="k in g.keys"
                        :key="k"
                        class="flex items-center justify-between gap-5 py-3.5"
                    >
                        <span class="min-w-0"
                            ><b class="block font-medium">{{
                                SERVICES[k].label
                            }}</b
                            ><span class="text-xs text-muted-foreground">{{
                                blocked(k) ?? SERVICES[k].hint
                            }}</span></span
                        >
                        <Switch
                            :model-value="chosen[k]"
                            :disabled="blocked(k) !== null"
                            @update:model-value="c.services[k] = $event"
                        />
                    </label>
                </div>
            </fieldset>
            <Notice v-if="!connected.cloudflare"
                ><Link
                    :href="connections()"
                    class="font-semibold underline underline-offset-4"
                    >Connecte Cloudflare</Link
                >
                pour gérer la zone, le WAF et Turnstile. Tu pourras activer ces
                services plus tard.</Notice
            >
            <Field
                v-if="chosen.search_console"
                v-slot="f"
                label="Sitemap à soumettre"
                optional
                :error="errors.sitemap"
            >
                <Input
                    v-bind="f"
                    v-model="c.sitemap"
                    type="url"
                    :placeholder="sitemapExample"
                />
            </Field>
            <fieldset class="min-w-0">
                <legend class="mb-1 text-[17px] font-semibold">
                    Envoi d’emails
                </legend>
                <label class="flex items-center justify-between gap-5 py-3.5">
                    <span
                        ><b class="block font-medium">Resend</b
                        ><span class="text-xs text-muted-foreground">{{
                            connected.resend
                                ? 'Emails de ton application, avec une clé limitée à ce domaine. Ta réception n’est pas modifiée.'
                                : 'Resend n’est pas connecté.'
                        }}</span></span
                    >
                    <Switch
                        v-model="c.mail.enabled"
                        :disabled="!connected.resend"
                    />
                </label>
                <div
                    v-if="c.mail.enabled"
                    class="mt-2 grid grid-cols-1 gap-4 sm:grid-cols-2"
                >
                    <Field
                        v-slot="f"
                        label="Domaine d’envoi"
                        optional
                        hint="Un sous-domaine isole la réputation de tes envois."
                        :error="errors['mail.fqdn']"
                    >
                        <Input
                            v-bind="f"
                            v-model="c.mail.fqdn"
                            class="font-mono"
                            :placeholder="ascii"
                            autocapitalize="off"
                        />
                    </Field>
                    <Field
                        v-slot="f"
                        label="Adresse d’expédition"
                        optional
                        :error="errors['mail.from_address']"
                    >
                        <Input
                            v-bind="f"
                            v-model="c.mail.from_address"
                            type="email"
                            :placeholder="`noreply@${c.mail.fqdn || ascii}`"
                        />
                    </Field>
                    <Field
                        v-slot="f"
                        label="Nom affiché"
                        optional
                        :error="errors['mail.from_name']"
                    >
                        <Input
                            v-bind="f"
                            v-model="c.mail.from_name"
                            maxlength="80"
                        />
                    </Field>
                    <Field
                        v-slot="f"
                        label="Région d’envoi"
                        hint="Choisie à la création, elle ne se change plus ensuite."
                    >
                        <SelectBox
                            v-bind="f"
                            v-model="c.mail.region"
                            :options="[
                                {
                                    value: 'eu-west-1',
                                    label: 'Irlande',
                                },
                                {
                                    value: 'us-east-1',
                                    label: 'Virginie du Nord',
                                },
                                {
                                    value: 'sa-east-1',
                                    label: 'São Paulo',
                                },
                                {
                                    value: 'ap-northeast-1',
                                    label: 'Tokyo',
                                },
                            ]"
                        />
                    </Field>
                </div>
            </fieldset>
            <div class="flex justify-between border-t pt-5">
                <Button type="button" variant="outline" @click="previous"
                    >Retour</Button
                >
                <Button type="submit" :disabled="busy"
                    ><Spinner v-if="busy" />Voir le récapitulatif</Button
                >
            </div>
        </form>

        <!-- 4 · Validation -->
        <form
            v-else
            class="grid grid-cols-1 gap-5 panel p-4 sm:p-6"
            @submit.prevent="launch"
        >
            <div>
                <h2
                    data-etape
                    tabindex="-1"
                    class="text-[17px] font-semibold outline-none"
                >
                    {{ unicode }} : ce qui va changer
                </h2>
                <p class="mt-1 text-[13px] text-muted-foreground">
                    Rien n’est encore fait. Chaque étape est conservée si une
                    autre échoue.
                </p>
            </div>
            <p role="status" class="sr-only">
                {{
                    busy && !plan
                        ? 'Préparation du récapitulatif…'
                        : plan
                          ? 'Récapitulatif prêt.'
                          : ''
                }}
            </p>
            <div v-if="!plan && busy" class="grid gap-3" aria-hidden="true">
                <Skeleton v-for="i in 5" :key="i" class="h-14" />
            </div>
            <Button
                v-else-if="!plan"
                type="button"
                variant="outline"
                class="w-fit"
                @click="buildPlan"
                >Recalculer le récapitulatif</Button
            >
            <template v-else>
                <Notice
                    v-for="i in plan.issues"
                    :key="i.message"
                    :tone="i.level === 'error' ? 'danger' : 'warn'"
                    >{{ i.message }}</Notice
                >
                <ol v-if="plan.steps.length" class="divide-y border-y">
                    <li
                        v-for="(s, i) in plan.steps"
                        :key="s.key"
                        class="flex gap-3.5 py-3.5"
                    >
                        <span
                            class="grid size-6 shrink-0 place-items-center rounded-full bg-muted text-xs font-semibold tabular-nums"
                            >{{ i + 1 }}</span
                        >
                        <div class="min-w-0 flex-1">
                            <p class="font-medium [overflow-wrap:anywhere]">
                                {{ s.label }}
                            </p>
                            <p
                                class="mt-0.5 text-xs leading-relaxed [overflow-wrap:anywhere] text-muted-foreground"
                            >
                                {{ s.detail }}
                            </p>
                            <ul
                                v-if="s.records?.length"
                                class="mt-2 grid gap-1 rounded-md bg-muted p-3 font-mono text-xs"
                            >
                                <li
                                    v-for="r in s.records"
                                    :key="r.type + r.name + r.content"
                                    class="break-all"
                                >
                                    {{ r.type }} {{ r.name }} → {{ r.content }}
                                </li>
                            </ul>
                        </div>
                    </li>
                </ol>
                <Notice v-else
                    >Aucune action externe : la fiche est enregistrée ici, rien
                    ne change chez tes fournisseurs.</Notice
                >

                <section
                    v-if="plan.price"
                    class="grid gap-4 rounded-lg border border-primary p-4"
                    aria-label="Commande"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-2"
                    >
                        <p class="font-semibold">
                            {{ unicode }} chez
                            {{ offer?.registrar ?? 'ton registrar' }}
                        </p>
                        <p
                            class="text-xl font-[650] whitespace-nowrap tabular-nums"
                        >
                            {{ money(plan.price.amount, plan.price.currency) }}
                            <span class="text-xs font-normal">{{
                                plan.price.taxes_included ? 'TTC' : 'HT'
                            }}</span>
                        </p>
                    </div>
                    <p class="text-[13px] text-muted-foreground">
                        Pour un an. Renouvellement :
                        {{
                            plan.price.renewal === null
                                ? 'prix non communiqué par le registrar'
                                : `${money(plan.price.renewal, plan.price.currency)} par an`
                        }}. Une commande de domaine n’est pas remboursable.
                    </p>
                    <Field
                        v-slot="f"
                        :label="`Saisis « ${ascii} » pour confirmer le nom exact`"
                        :error="errors.confirm_fqdn"
                    >
                        <Input
                            v-bind="f"
                            v-model="confirmName"
                            class="font-mono"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                        />
                    </Field>
                    <label class="flex items-start gap-3 text-[13px]"
                        ><Checkbox
                            v-model="confirmRenewal"
                            class="mt-0.5"
                        /><span
                            >J’accepte ce prix et les conditions de
                            renouvellement.</span
                        ></label
                    >
                </section>

                <div>
                    <Button
                        v-if="!saving"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="-ml-2.5"
                        @click="saving = true"
                        ><Bookmark />Garder ces choix comme modèle</Button
                    >
                    <div v-else class="flex flex-wrap items-end gap-2">
                        <Field
                            v-slot="f"
                            label="Nom du modèle"
                            class="min-w-48 flex-1"
                        >
                            <Input
                                v-bind="f"
                                v-model="templateName"
                                maxlength="60"
                                @keydown.enter.prevent="saveTemplate"
                            />
                        </Field>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="!templateName"
                            @click="saveTemplate"
                            >Enregistrer le modèle</Button
                        >
                    </div>
                </div>
            </template>
            <p
                v-if="blocker"
                id="lancement-raison"
                class="text-right text-xs text-muted-foreground"
            >
                {{ blocker }}
            </p>
            <div class="flex justify-between border-t pt-5">
                <Button
                    type="button"
                    variant="outline"
                    :disabled="busy"
                    @click="previous"
                    >Retour</Button
                >
                <Button
                    type="submit"
                    :disabled="!canLaunch"
                    :aria-describedby="blocker ? 'lancement-raison' : undefined"
                    ><Spinner v-if="busy && plan" />{{
                        plan?.price
                            ? `Commander pour ${money(plan.price.amount, plan.price.currency)}`
                            : plan?.steps.length
                              ? 'Lancer la mise en place'
                              : 'Enregistrer'
                    }}</Button
                >
            </div>
        </form>
    </div>
</template>
