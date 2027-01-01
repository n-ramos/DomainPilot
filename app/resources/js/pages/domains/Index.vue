<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Download, Globe, Plus, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import DomainList from '@/components/domain/DomainList.vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import FilterChips from '@/components/filters/FilterChips.vue';
import FilterSheet from '@/components/filters/FilterSheet.vue';
import type { FilterGroup } from '@/components/filters/types';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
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
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { useFilters } from '@/composables/useFilters';
import { plural } from '@/lib/format';
import { index as connections } from '@/routes/connections';
import { importMethod } from '@/routes/domains';
import { create } from '@/routes/wizard';
import type { DomainCard, Ref } from '@/types';

const props = defineProps<{
    domains: {
        data: DomainCard[];
        page: number;
        pages: number;
        total: number;
    };
    filters: Record<string, string>;
    options: {
        projects: (Ref & { client: string | null })[];
        registrars: Ref[];
        servers: Ref[];
    };
    importable?: {
        fqdn: string;
        unicode: string;
        sources: string[];
        routes: number;
        cloudflare: 'active' | 'pending' | null;
        ignored: boolean;
    }[];
    auto_sync: boolean;
}>();

const user = computed(() => usePage().props.auth.user);
const KEYS = [
    'q',
    'statut',
    'projet',
    'registrar',
    'serveur',
    'mail',
    'service',
] as const;
const {
    filters,
    loading: filtering,
    reset,
} = useFilters(KEYS, props.filters, ['domains', 'filters']);
const filtered = computed(() => KEYS.some((k) => filters[k] !== ''));
const list = (items: Ref[]) =>
    items.map((i) => ({ value: String(i.id), label: i.name }));
const groups = computed<FilterGroup[]>(() =>
    [
        {
            key: 'statut',
            label: 'Statut',
            options: [
                { value: 'active', label: 'Actifs' },
                { value: 'incident', label: 'À vérifier' },
                { value: 'pending', label: 'En attente' },
                { value: 'reserved', label: 'Réservés' },
                { value: 'expiring', label: 'Expirent bientôt' },
                { value: 'archived', label: 'Archivés' },
            ],
        },
        {
            key: 'projet',
            label: 'Projet',
            options: list(props.options.projects),
        },
        {
            key: 'serveur',
            label: 'Serveur',
            options: list(props.options.servers),
        },
        {
            key: 'registrar',
            label: 'Registrar',
            options: [
                ...list(props.options.registrars),
                { value: 'externe', label: 'Registrar externe' },
            ],
        },
        {
            key: 'service',
            label: 'Service actif',
            options: [
                { value: 'cloudflare', label: 'Cloudflare' },
                { value: 'waf', label: 'WAF' },
                { value: 'dnssec', label: 'DNSSEC' },
                { value: 'turnstile', label: 'Turnstile' },
                { value: 'search_console', label: 'Search Console' },
                { value: 'monitoring', label: 'Surveillance' },
                { value: 'preview', label: 'Aperçus' },
            ],
        },
        {
            key: 'mail',
            label: 'Messagerie',
            all: 'Avec ou sans Resend',
            options: [
                { value: 'oui', label: 'Avec Resend' },
                { value: 'non', label: 'Sans Resend' },
            ],
        },
    ].filter((g) => g.options.length),
);
const set = (key: string, value: string) =>
    (filters[key as (typeof KEYS)[number]] = value);

const importing = ref(false);
const loading = ref(false);
const failed = ref(false);
const form = useForm({
    domains: [] as string[],
    project_id: null as number | null,
    auto: true,
});
const all = computed({
    get: () =>
        !!props.importable?.length &&
        form.domains.length === props.importable.length,
    set: (on) =>
        (form.domains = on ? (props.importable ?? []).map((d) => d.fqdn) : []),
});

function openImport() {
    importing.value = true;
    failed.value = false;
    form.reset();
    router.reload({
        only: ['importable'],
        onStart: () => (loading.value = true),
        onFinish: () => {
            loading.value = false;
            failed.value = props.importable === undefined;
            // Tout est proposé, sauf ce qui a déjà été écarté.
            form.domains = (props.importable ?? [])
                .filter((d) => !d.ignored)
                .map((d) => d.fqdn);
        },
    });
}

const toggle = (fqdn: string, on: boolean | 'indeterminate') =>
    (form.domains = on
        ? [...form.domains, fqdn]
        : form.domains.filter((d) => d !== fqdn));
const submit = () =>
    form.submit(importMethod(), { onSuccess: () => (importing.value = false) });
</script>

<template>
    <PageHeader title="Domaines" text="Gère les domaines et leurs services.">
        <template v-if="user.owner">
            <Button variant="outline" @click="openImport"
                ><Download />Importer</Button
            >
            <Button as-child
                ><Link :href="create()"
                    ><Plus />Ajouter un domaine</Link
                ></Button
            >
        </template>
    </PageHeader>

    <DomainList
        :title="plural(domains.total, 'domaine')"
        :domains="domains.data"
    >
        <template #filters>
            <SearchInput
                v-model="filters.q"
                label="Rechercher un domaine, un client ou un projet"
                placeholder="Nom, client, projet…"
                class="max-sm:order-first max-sm:w-full sm:w-56"
            />
            <FilterSheet
                :groups="groups"
                :filters="filters"
                :result="plural(domains.total, 'domaine')"
                :loading="filtering"
                @set="set"
            />
        </template>
        <template #chips>
            <FilterChips
                :groups="groups"
                :filters="filters"
                @remove="set($event, '')"
            />
        </template>
        <template #empty>
            <EmptyState
                v-if="filtered"
                :icon="Search"
                title="Aucun domaine ne correspond"
                text="Élargis la recherche ou retire un filtre."
                class="border-t"
            >
                <Button variant="outline" @click="reset"
                    >Effacer les filtres</Button
                >
            </EmptyState>
            <EmptyState
                v-else
                :icon="Globe"
                title="Aucun domaine pour l’instant"
                text="DomainPilot retrouve tes domaines, leurs sites et leur protection Cloudflare, sans rien modifier chez tes fournisseurs."
                class="border-t"
            >
                <Button v-if="user.owner" variant="outline" @click="openImport"
                    >Retrouver mes domaines</Button
                >
            </EmptyState>
        </template>
        <template #footer>
            <Pagination :page="domains.page" :pages="domains.pages" />
        </template>
    </DomainList>

    <Dialog v-model:open="importing">
        <DialogContent class="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>Relier mes domaines existants</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >Lecture seule : rien ne change chez tes fournisseurs. Le
                    registrar, la zone DNS et les sites de tes serveurs sont
                    reliés automatiquement.</DialogDescription
                >
            </DialogHeader>
            <div v-if="loading" class="grid gap-2" aria-label="Chargement">
                <Skeleton v-for="i in 4" :key="i" class="h-12" />
            </div>
            <EmptyState
                v-else-if="failed"
                :icon="Download"
                title="La liste n’a pas pu être chargée"
                text="Vérifie ta connexion, puis recommence."
            >
                <Button variant="outline" @click="openImport">Réessayer</Button>
            </EmptyState>
            <EmptyState
                v-else-if="!importable?.length"
                :icon="Download"
                title="Aucun nouveau domaine"
                text="Tout ce que tes comptes connectés contiennent est déjà suivi. Synchronise une connexion si tu viens d’acheter un domaine."
            >
                <Button as-child variant="outline"
                    ><Link :href="connections()"
                        >Voir les connexions</Link
                    ></Button
                >
            </EmptyState>
            <form v-else class="grid min-w-0 gap-4" @submit.prevent="submit">
                <div class="rounded-md border">
                    <label
                        class="flex items-center gap-3 border-b bg-muted px-3.5 py-2.5 text-[13px] font-medium"
                    >
                        <Checkbox v-model="all" />Tout sélectionner ({{
                            importable.length
                        }})
                    </label>
                    <ul class="max-h-72 divide-y overflow-y-auto">
                        <li v-for="d in importable" :key="d.fqdn">
                            <label
                                class="flex items-center gap-3 px-3.5 py-2.5 text-[13px]"
                            >
                                <Checkbox
                                    :model-value="form.domains.includes(d.fqdn)"
                                    @update:model-value="toggle(d.fqdn, $event)"
                                />
                                <span
                                    class="min-w-0 flex-1 font-medium [overflow-wrap:anywhere]"
                                    >{{ d.unicode }}</span
                                >
                                <span
                                    class="text-right text-xs text-muted-foreground"
                                    >{{ d.sources.join(', ') }}<br />{{
                                        d.routes
                                            ? plural(d.routes, 'site')
                                            : 'Aucun site'
                                    }}<template
                                        v-if="d.cloudflare === 'pending'"
                                        ><br />Cloudflare en attente</template
                                    ></span
                                >
                            </label>
                        </li>
                    </ul>
                </div>
                <Field
                    v-if="options.projects.length"
                    v-slot="f"
                    label="Projet"
                    optional
                >
                    <SelectBox
                        v-bind="f"
                        v-model="form.project_id"
                        :options="[
                            { value: null, label: 'Aucun projet' },
                            ...options.projects.map((p) => ({
                                value: p.id,
                                label: p.name,
                            })),
                        ]"
                    />
                </Field>
                <label class="flex items-start gap-3 text-[13px]">
                    <Checkbox v-model="form.auto" class="mt-0.5" />
                    <span
                        ><span class="font-medium">Garder synchronisé</span>
                        <span
                            class="block text-xs leading-relaxed text-muted-foreground"
                            >Chaque heure, les nouveaux domaines et sites sont
                            reliés tout seuls. Ce que tu décoches ici reste
                            écarté.</span
                        ></span
                    >
                </label>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="importing = false"
                        >Annuler</Button
                    >
                    <Button
                        type="submit"
                        :disabled="!form.domains.length || form.processing"
                        ><Spinner v-if="form.processing" />{{
                            form.domains.length
                                ? `Importer ${plural(form.domains.length, 'domaine')}`
                                : 'Sélectionne un domaine'
                        }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
