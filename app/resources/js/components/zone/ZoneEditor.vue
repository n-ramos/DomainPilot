<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    Cloud,
    Copy,
    Download,
    Ellipsis,
    FileUp,
    History,
    Network,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Trash2,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import SearchInput from '@/components/SearchInput.vue';
import SelectBox from '@/components/SelectBox.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Spinner } from '@/components/ui/spinner';
import DiffList from '@/components/zone/DiffList.vue';
import type { Draft } from '@/components/zone/RecordFields.vue';
import RecordFields from '@/components/zone/RecordFields.vue';
import { confirm, secure } from '@/composables/useDialogs';
import { ago, dateTime, ORIGINS, plural } from '@/lib/format';
import { keepFocus } from '@/lib/focus';
import { errorMessage, HttpError, json } from '@/lib/http';
import {
    apply,
    exportMethod,
    inventory,
    parse,
    preview,
    sync,
    version,
} from '@/routes/zones';
import type { DnsRecord, DnsType, DomainPage, ZoneDiff } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();
const id = computed(() => props.domain.id);

// --- liste
const wide = useMediaQuery('(min-width: 640px)');
const PER_PAGE = 50;
const q = ref('');
const type = ref('');
const origin = ref('');
const page = ref(1);
const records = computed(() => props.zone?.records ?? []);
const uniq = (values: string[]) => [...new Set(values)].sort();
const filtered = computed(() => {
    const s = q.value.trim().toLowerCase();

    return records.value.filter(
        (r) =>
            (!type.value || r.type === type.value) &&
            (!origin.value || r.origin === origin.value) &&
            (!s ||
                `${r.name} ${r.content} ${r.comment ?? ''}`
                    .toLowerCase()
                    .includes(s)),
    );
});
const pages = computed(() => Math.ceil(filtered.value.length / PER_PAGE));
const rows = computed(() =>
    filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE),
);
watch([q, type, origin], () => (page.value = 1));
const ttl = (n: number) =>
    n <= 1
        ? 'Auto'
        : n % 3600 === 0
          ? `${n / 3600} h`
          : `${Math.round(n / 60)} min`;
const value = (r: DnsRecord) =>
    r.priority !== null ? `${r.priority} ${r.content}` : r.content;
const proxiable = (r: DnsRecord) => ['A', 'AAAA', 'CNAME'].includes(r.type);

// --- modification : formulaire, puis comparaison, puis application
const mode = ref<'edit' | 'delete' | 'import' | 'history' | null>(null);
const editing = ref<DnsRecord | null>(null);
const draft = ref<Draft>(blank());
const errors = ref<Record<string, string>>({});
const failure = ref('');
const busy = ref(false);
const diff = ref<ZoneDiff | null>(null);
const reason = ref('');
const open = computed({
    get: () => mode.value !== null || diff.value !== null,
    set: (on) => !on && void dismiss(),
});

function blank(): Draft {
    return {
        type: 'A' as DnsType,
        name: '@',
        content: '',
        ttl: 1,
        priority: null,
        proxied: false,
        comment: '',
    };
}

/** Une réponse arrivée après la fermeture ne doit pas rouvrir la fenêtre, ni remplacer la suivante. */
let request = 0;

function close() {
    request++;
    busy.value = false;
    mode.value = null;
    diff.value = null;
    failure.value = '';
    errors.value = {};
}

/** L'entrée telle qu'elle était à l'ouverture du formulaire. */
let initial = '';

async function dismiss() {
    const importing = mode.value === 'import' && content.value !== '';
    const edited =
        mode.value === 'edit' && JSON.stringify(draft.value) !== initial;

    if (
        (importing || edited) &&
        !(await confirm({
            title: importing
                ? 'Abandonner cet import ?'
                : 'Abandonner cette saisie ?',
            text: importing
                ? 'Le contenu collé sera perdu. Aucune entrée n’a été modifiée.'
                : 'Ce que tu as saisi sera perdu. Aucune entrée n’a été modifiée.',
            action: 'Abandonner',
        }))
    ) {
        return;
    }

    close();
}

function edit(r: DnsRecord | null, duplicate = false) {
    close();
    editing.value = duplicate ? null : r;
    draft.value = r ? { ...r, comment: r.comment ?? '' } : blank();
    initial = JSON.stringify(draft.value);
    mode.value = 'edit';
}

async function compare(run: () => Promise<ZoneDiff>, why: string) {
    const current = ++request;
    const refocus = keepFocus();
    busy.value = true;
    failure.value = '';
    errors.value = {};

    try {
        const result = await run();

        if (current !== request) {
            return;
        }

        diff.value = result;
        reason.value = why;
    } catch (e) {
        if (current !== request) {
            return;
        }

        if (e instanceof HttpError) {
            errors.value = Object.fromEntries(
                Object.entries(e.errors).map(([k, v]) => [
                    k.replace(/^upsert\.\d+\./, ''),
                    v,
                ]),
            );
        }

        const known = [
            'type',
            'name',
            'content',
            'ttl',
            'priority',
            'proxied',
            'comment',
        ];

        if (
            mode.value !== 'edit' ||
            !Object.keys(errors.value).some((k) => known.includes(k))
        ) {
            failure.value = errorMessage(e);
        }
    } finally {
        if (current === request) {
            busy.value = false;
            refocus();
        }
    }
}

const label = (r: { type: string; name: string }) => `${r.type} ${r.name}`;
const submit = () =>
    compare(
        () =>
            json(preview(id.value), {
                upsert: [
                    {
                        ...draft.value,
                        replaces: editing.value,
                        origin: editing.value?.origin ?? 'manual',
                    },
                ],
                delete: [],
            }),
        `${editing.value ? 'Modification' : 'Ajout'} de ${label(draft.value)}`,
    );

function remove(r: DnsRecord) {
    close();
    editing.value = r;
    mode.value = 'delete';
    void compare(
        () => json(preview(id.value), { upsert: [], delete: [r] }),
        `Suppression de ${label(r)}`,
    );
}

const restore = (v: { id: number; at: string }) =>
    compare(
        () => json(version({ domain: id.value, version: v.id })),
        `Retour à la version du ${dateTime(v.at)}`,
    );

async function run() {
    const d = diff.value;

    if (!d || busy.value) {
        return;
    }

    await secure(() => {
        busy.value = true;
        router.post(
            apply(id.value).url,
            {
                changes: d.changes,
                target_hash: d.target_hash,
                reason: reason.value.slice(0, 120),
            },
            {
                preserveScroll: true,
                onSuccess: close,
                onError: (e) => {
                    diff.value = null;
                    failure.value = Object.values(e)[0] ?? '';
                },
                onFinish: () => (busy.value = false),
            },
        );
    });
}

// --- import
const content = ref('');
const complete = ref(false);
const replaceAll = ref(false);
const skipped = ref<string[]>([]);

function openImport() {
    close();
    content.value = '';
    complete.value = false;
    replaceAll.value = false;
    skipped.value = [];
    mode.value = 'import';
}

async function readFile(event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];

    if (file) {
        content.value = await file.text();
    }
}

const same = (a: DnsRecord, b: DnsRecord) =>
    a.type === b.type &&
    a.name === b.name &&
    a.content === b.content &&
    a.priority === b.priority;

const compareImport = () =>
    compare(async () => {
        const read = await json<{ records: DnsRecord[]; skipped: string[] }>(
            parse(id.value),
            { content: content.value },
        );
        skipped.value = read.skipped;
        // Les serveurs de noms de la racine appartiennent au fournisseur actif.
        const incoming = read.records.filter(
            (r) => !(r.type === 'NS' && r.name === '@'),
        );
        const upsert = incoming.filter(
            (r) => !records.value.some((x) => same(x, r)),
        );
        const gone = replaceAll.value
            ? records.value.filter(
                  (r) =>
                      !(r.type === 'NS' && r.name === '@') &&
                      !incoming.some((x) => same(x, r)),
              )
            : [];

        return json<ZoneDiff>(preview(id.value), { upsert, delete: gone });
    }, 'Import de zone');

const saveInventory = () =>
    router.post(
        inventory(id.value).url,
        { content: content.value, complete: complete.value },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onSuccess: close,
            onError: (e) => (failure.value = Object.values(e)[0] ?? ''),
            onFinish: () => (busy.value = false),
        },
    );
/** Une suppression n'a pas de formulaire où revenir. */
const back = () => (mode.value === 'delete' ? close() : (diff.value = null));
const deletion = computed(
    () =>
        !!diff.value?.changes.length &&
        diff.value.changes.every((c) => c.op === 'delete'),
);
const remote = computed(() => !!props.zone?.remote);
const title = computed(() =>
    mode.value === 'delete'
        ? 'Supprimer une entrée'
        : diff.value
          ? 'Vérifier les changements'
          : mode.value === 'import'
            ? 'Importer une zone'
            : mode.value === 'history'
              ? 'Historique de la zone'
              : editing.value
                ? 'Modifier une entrée'
                : 'Ajouter une entrée',
);
const synced = ref(false);
const refresh = () =>
    router.post(
        sync(id.value).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (synced.value = true),
            onFinish: () => (synced.value = false),
        },
    );
const th =
    'border-y bg-muted px-4 py-2.5 text-left text-xs font-medium whitespace-nowrap text-muted-foreground';
</script>

<template>
    <template v-if="zone">
        <Notice
            v-for="i in zone.issues"
            :key="i.code + i.message"
            :tone="i.level === 'error' ? 'danger' : 'warn'"
            >{{ i.message }}</Notice
        >
        <Notice v-if="!remote">
            {{
                records.length
                    ? 'Zone tenue ici à titre de suivi : aucun fournisseur DNS connecté ne la publie. Les changements sont à reporter chez ton hébergeur DNS.'
                    : 'Aucun fournisseur DNS connecté ne publie cette zone. Importe un export pour la suivre ici, ou confie-la à Cloudflare depuis « Configurer ».'
            }}
        </Notice>

        <section class="min-w-0 overflow-hidden panel">
            <div
                class="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5"
            >
                <div class="min-w-0">
                    <h2 class="text-[17px] font-semibold">
                        <span role="status"
                            >{{
                                filtered.length === records.length
                                    ? ''
                                    : `${filtered.length} sur `
                            }}{{ plural(records.length, 'entrée') }}</span
                        >
                    </h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ zone.provider ?? 'Suivi local'
                        }}<template v-if="remote"
                            >, relue {{ ago(zone.synced_at) }}</template
                        >
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="remote && can.edit"
                        variant="outline"
                        size="icon"
                        aria-label="Relire la zone chez le fournisseur"
                        :disabled="synced"
                        @click="refresh"
                        ><RefreshCw :class="{ 'animate-spin': synced }"
                    /></Button>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button variant="outline"><Ellipsis />Zone</Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="min-w-52">
                            <DropdownMenuItem
                                v-if="can.edit"
                                @select="openImport"
                                ><FileUp />Importer</DropdownMenuItem
                            >
                            <DropdownMenuItem as-child
                                ><a
                                    :href="
                                        exportMethod({
                                            domain: domain.id,
                                            format: 'bind',
                                        }).url
                                    "
                                    download
                                    ><Download />Exporter en BIND</a
                                ></DropdownMenuItem
                            >
                            <DropdownMenuItem as-child
                                ><a
                                    :href="
                                        exportMethod({
                                            domain: domain.id,
                                            format: 'json',
                                        }).url
                                    "
                                    download
                                    ><Download />Exporter en JSON</a
                                ></DropdownMenuItem
                            >
                            <DropdownMenuSeparator />
                            <DropdownMenuItem @select="mode = 'history'"
                                ><History />Historique</DropdownMenuItem
                            >
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <Button v-if="can.edit" @click="edit(null)"
                        ><Plus />Ajouter une entrée</Button
                    >
                </div>
                <div
                    v-if="records.length > 5"
                    class="grid w-full grid-cols-2 gap-2 sm:grid-cols-[minmax(0,1fr)_150px_200px]"
                >
                    <SearchInput
                        v-model="q"
                        label="Rechercher dans la zone"
                        placeholder="Nom, valeur, commentaire…"
                        class="max-sm:col-span-2"
                    />
                    <SelectBox
                        v-model="type"
                        aria-label="Type"
                        :options="[
                            {
                                value: '',
                                label: wide ? 'Tous les types' : 'Type',
                            },
                            ...uniq(records.map((r) => r.type)).map((t) => ({
                                value: t,
                                label: t,
                            })),
                        ]"
                    />
                    <SelectBox
                        v-model="origin"
                        aria-label="Origine"
                        :options="[
                            {
                                value: '',
                                label: wide ? 'Toutes les origines' : 'Origine',
                            },
                            ...uniq(records.map((r) => r.origin)).map((o) => ({
                                value: o,
                                label: ORIGINS[o] ?? 'Autre',
                            })),
                        ]"
                    />
                </div>
            </div>

            <template v-if="rows.length">
                <div class="hidden min-w-0 overflow-x-auto md:block">
                    <table class="w-full border-collapse text-[13px]">
                        <thead>
                            <tr>
                                <th scope="col" :class="[th, 'pl-5']">Type</th>
                                <th scope="col" :class="th">Nom</th>
                                <th scope="col" :class="th">Valeur</th>
                                <th scope="col" :class="th">Proxy</th>
                                <th scope="col" :class="th">TTL</th>
                                <th
                                    scope="col"
                                    :class="[th, 'hidden lg:table-cell']"
                                >
                                    Origine
                                </th>
                                <th
                                    v-if="can.edit"
                                    scope="col"
                                    :class="[th, 'text-right']"
                                >
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="r in rows"
                                :key="r.id"
                                class="hover:bg-accent/60"
                            >
                                <td class="py-3 pr-4 pl-5">
                                    <span
                                        class="rounded-sm bg-muted px-1.5 py-1 font-mono text-[11px] font-semibold max-sm:text-[12px]"
                                        >{{ r.type }}</span
                                    >
                                </td>
                                <td
                                    class="max-w-48 px-4 py-3 font-medium break-all"
                                >
                                    {{ r.name }}
                                </td>
                                <td class="max-w-80 px-4 py-3">
                                    <span
                                        class="line-clamp-2 font-mono text-xs break-all"
                                        :title="value(r)"
                                        >{{ value(r) }}</span
                                    >
                                    <span
                                        v-if="r.comment"
                                        class="mt-0.5 block text-xs text-muted-foreground"
                                        >{{ r.comment }}</span
                                    >
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <span
                                        v-if="r.proxied"
                                        class="inline-flex items-center gap-1.5 text-brand"
                                        ><Cloud class="size-4" />Proxifié</span
                                    >
                                    <span
                                        v-else
                                        class="text-muted-foreground"
                                        >{{
                                            proxiable(r) && zone.proxy
                                                ? 'DNS seul'
                                                : '—'
                                        }}</span
                                    >
                                </td>
                                <td
                                    class="px-4 py-3 whitespace-nowrap tabular-nums"
                                >
                                    {{ ttl(r.ttl) }}
                                </td>
                                <td
                                    class="hidden px-4 py-3 text-muted-foreground lg:table-cell"
                                >
                                    {{ ORIGINS[r.origin] ?? 'Autre' }}
                                </td>
                                <td
                                    v-if="can.edit"
                                    class="px-3 py-2 text-right whitespace-nowrap"
                                >
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :aria-label="`Modifier ${label(r)}`"
                                        title="Modifier"
                                        @click="edit(r)"
                                        ><Pencil
                                    /></Button>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :aria-label="`Dupliquer ${label(r)}`"
                                        title="Dupliquer"
                                        @click="edit(r, true)"
                                        ><Copy
                                    /></Button>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :aria-label="`Supprimer ${label(r)}`"
                                        title="Supprimer"
                                        @click="remove(r)"
                                        ><Trash2
                                    /></Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ul class="divide-y border-t md:hidden">
                    <li
                        v-for="r in rows"
                        :key="r.id"
                        class="flex items-start gap-3 px-4 py-3.5"
                    >
                        <span
                            class="mt-0.5 w-14 shrink-0 rounded-sm bg-muted py-1 text-center font-mono text-[11px] font-semibold max-sm:text-[12px]"
                            >{{ r.type }}</span
                        >
                        <div class="min-w-0 flex-1">
                            <p class="font-medium break-all">{{ r.name }}</p>
                            <p
                                class="mt-0.5 line-clamp-3 font-mono text-xs break-all"
                            >
                                {{ value(r) }}
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                TTL {{ ttl(r.ttl)
                                }}{{ r.proxied ? ', proxifié' : '' }},
                                {{ ORIGINS[r.origin] ?? 'Autre' }}
                            </p>
                        </div>
                        <DropdownMenu v-if="can.edit">
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    :aria-label="`Actions pour ${label(r)}`"
                                    ><Ellipsis
                                /></Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem @select="edit(r)"
                                    ><Pencil />Modifier</DropdownMenuItem
                                >
                                <DropdownMenuItem @select="edit(r, true)"
                                    ><Copy />Dupliquer</DropdownMenuItem
                                >
                                <DropdownMenuItem
                                    variant="destructive"
                                    @select="remove(r)"
                                    ><Trash2 />Supprimer</DropdownMenuItem
                                >
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </li>
                </ul>
                <div
                    v-if="pages > 1"
                    class="flex items-center justify-between border-t px-5 py-3 text-[13px]"
                >
                    <span class="text-muted-foreground tabular-nums"
                        >Page {{ page }} sur {{ pages }}</span
                    >
                    <span class="flex gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="page === 1"
                            @click="page--"
                            >Précédente</Button
                        >
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="page === pages"
                            @click="page++"
                            >Suivante</Button
                        >
                    </span>
                </div>
            </template>
            <EmptyState
                v-else-if="records.length"
                :icon="Search"
                title="Aucune entrée ne correspond"
                class="border-t"
            >
                <Button
                    variant="outline"
                    @click="
                        q = '';
                        type = '';
                        origin = '';
                    "
                    >Effacer les filtres</Button
                >
            </EmptyState>
            <EmptyState
                v-else
                :icon="Network"
                title="Zone vide"
                text="Ajoute une première entrée, ou importe un export BIND ou JSON de ton hébergeur DNS actuel."
                class="border-t"
            />
        </section>
    </template>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription class="leading-relaxed">{{
                    diff
                        ? diff.remote
                            ? `La zone de ${domain.unicode} vient d’être relue. Rien n’est écrit avant ta validation.`
                            : 'Changement enregistré ici seulement : pense à le reporter chez ton hébergeur DNS.'
                        : mode === 'import'
                          ? 'Colle un export BIND ou JSON, ou choisis un fichier. Tu verras les changements avant de les appliquer.'
                          : mode === 'history'
                            ? 'Chaque écriture garde la version précédente. Une restauration passe aussi par une comparaison.'
                            : domain.unicode
                }}</DialogDescription>
            </DialogHeader>

            <Notice v-if="failure" tone="danger">{{ failure }}</Notice>

            <template v-if="diff">
                <Notice v-if="diff.drift" tone="warn"
                    >La zone avait été modifiée ailleurs. La comparaison part de
                    l’état actuel chez le fournisseur.</Notice
                >
                <Notice
                    v-for="i in diff.issues"
                    :key="i.code + i.message"
                    :tone="i.level === 'error' ? 'danger' : 'warn'"
                    >{{ i.message }}</Notice
                >
                <Notice v-if="skipped.length && mode === 'import'" tone="warn"
                    >{{
                        plural(
                            skipped.length,
                            'ligne ignorée',
                            'lignes ignorées',
                        )
                    }}
                    : type non pris en charge. {{ skipped[0] }}</Notice
                >
                <Notice v-if="!diff.changes.length"
                    >Aucune différence avec la zone actuelle.</Notice
                >
                <DiffList
                    v-else
                    :changes="diff.changes"
                    class="max-h-[45dvh] overflow-y-auto"
                />
                <DialogFooter>
                    <Button variant="outline" :disabled="busy" @click="back">{{
                        mode === 'delete' ? 'Annuler' : 'Retour'
                    }}</Button>
                    <Button
                        :variant="deletion ? 'destructive' : 'default'"
                        :disabled="diff.blocked || !diff.changes.length || busy"
                        @click="run"
                        ><Spinner v-if="busy" />{{
                            diff.blocked
                                ? 'Conflit à corriger'
                                : deletion
                                  ? diff.changes.length === 1
                                      ? 'Supprimer l’entrée'
                                      : `Supprimer ${diff.changes.length} entrées`
                                  : `Appliquer ${plural(diff.changes.length, 'changement')}`
                        }}</Button
                    >
                </DialogFooter>
            </template>

            <template v-else-if="mode === 'delete'">
                <p
                    v-if="busy"
                    role="status"
                    class="flex items-center gap-2.5 text-[13px] text-muted-foreground"
                >
                    <Spinner aria-hidden="true" />Comparaison en cours…
                </p>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="dismiss"
                        >Annuler</Button
                    >
                    <Button v-if="!busy && editing" @click="remove(editing)"
                        >Réessayer</Button
                    >
                </DialogFooter>
            </template>

            <form
                v-else-if="mode === 'edit'"
                class="grid gap-5"
                @submit.prevent="submit"
            >
                <RecordFields
                    v-model="draft"
                    :fqdn="domain.fqdn"
                    :proxy="zone?.proxy ?? false"
                    :errors="errors"
                />
                <DialogFooter>
                    <Button type="button" variant="outline" @click="dismiss"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="busy"
                        ><Spinner v-if="busy" />Voir les changements</Button
                    >
                </DialogFooter>
            </form>

            <form
                v-else-if="mode === 'import'"
                class="grid min-w-0 gap-4"
                @submit.prevent="compareImport"
            >
                <textarea
                    v-model="content"
                    aria-label="Contenu de l’export"
                    rows="8"
                    class="control h-auto! py-2.5 font-mono sm:text-xs"
                    placeholder="www 3600 IN A 203.0.113.10"
                    spellcheck="false"
                    required
                />
                <input
                    type="file"
                    aria-label="Choisir un fichier"
                    accept=".zone,.txt,.json,.bind,.db"
                    class="text-[13px] file:mr-3 file:rounded-md file:border file:bg-card file:px-3 file:py-2 file:text-[13px] file:font-medium"
                    @change="readFile"
                />
                <label class="flex items-start gap-3 text-[13px]"
                    ><Checkbox v-model="replaceAll" class="mt-0.5" /><span
                        >Retirer les entrées absentes de cet export</span
                    ></label
                >
                <label
                    v-if="can.own && !zone?.complete"
                    class="flex items-start gap-3 text-[13px]"
                    ><Checkbox v-model="complete" class="mt-0.5" /><span
                        >J’atteste que cet export contient toute ma zone
                        actuelle.
                        <span class="text-muted-foreground"
                            >Condition pour changer de serveurs de noms sans
                            rien perdre.</span
                        ></span
                    ></label
                >
                <DialogFooter>
                    <Button
                        v-if="complete"
                        type="button"
                        variant="outline"
                        :disabled="!content || busy"
                        @click="saveInventory"
                        >Enregistrer comme inventaire</Button
                    >
                    <Button type="submit" :disabled="!content || busy"
                        ><Spinner v-if="busy" />Voir les changements</Button
                    >
                </DialogFooter>
            </form>

            <template v-else-if="mode === 'history'">
                <ul v-if="zone?.versions.length" class="divide-y">
                    <li
                        v-for="v in zone.versions"
                        :key="v.id"
                        class="flex flex-wrap items-center justify-between gap-3 py-3"
                    >
                        <div class="min-w-0 flex-1 basis-48">
                            <p class="font-medium [overflow-wrap:anywhere]">
                                {{ v.reason }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ dateTime(v.at) }},
                                {{ plural(v.count, 'entrée')
                                }}{{ v.user ? `, ${v.user}` : '' }}
                            </p>
                        </div>
                        <Button
                            v-if="can.edit"
                            variant="outline"
                            size="sm"
                            :disabled="busy"
                            @click="restore(v)"
                            >Comparer et restaurer</Button
                        >
                    </li>
                </ul>
                <p v-else class="text-[13px] text-muted-foreground">
                    Aucune version enregistrée. La première apparaîtra à la
                    prochaine lecture ou modification.
                </p>
            </template>
        </DialogContent>
    </Dialog>
</template>
