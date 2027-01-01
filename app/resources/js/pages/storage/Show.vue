<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight, Download, File, Folder, FolderOpen } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { secure } from '@/composables/useDialogs';
import { bytes, date, plural } from '@/lib/format';
import { keepFocus } from '@/lib/focus';
import { errorMessage, json } from '@/lib/http';
import { download, index, objects, show } from '@/routes/storage';

type Page = {
    folders: string[];
    objects: {
        key: string;
        size: number;
        modified_at: string;
        archived: boolean;
    }[];
    next: string | null;
};
const props = defineProps<{
    storage: { id: number; name: string };
    bucket: string;
    prefix: string;
}>();

const blank = (): Page => ({ folders: [], objects: [], next: null });
const page = ref(blank());
const loading = ref(false);
const error = ref('');
const at = computed(() => ({
    connection: props.storage.id,
    bucket: props.bucket,
}));
let run = 0;

async function load(more = false) {
    const mine = ++run;
    const refocus = keepFocus();
    const suite = more ? page.value.next : null;

    if (!more) {
        page.value = blank();
    }

    loading.value = true;
    error.value = '';

    try {
        const data = await json<Page>(
            objects(at.value, { query: { prefixe: props.prefix, suite } }),
        );

        // Une réponse lente ne remplace pas le dossier ouvert depuis.
        if (mine === run) {
            page.value = {
                folders: [...page.value.folders, ...data.folders],
                objects: [...page.value.objects, ...data.objects],
                next: data.next,
            };
        }
    } catch (e) {
        if (mine === run) {
            error.value = errorMessage(e);
        }
    } finally {
        if (mine === run) {
            loading.value = false;
            refocus();
        }
    }
}

watch(
    () => [props.storage.id, props.bucket, props.prefix],
    () => void load(),
    { immediate: true },
);

const count = computed(
    () => page.value.folders.length + page.value.objects.length,
);
const folder = (prefixe: string) => show(at.value, { query: { prefixe } });
/** Nom dans le dossier ouvert. Une clé S3 peut contenir un segment vide. */
const label = (key: string) =>
    key.slice(props.prefix.length).replace(/\/$/, '') || '(sans nom)';
const crumbs = computed(() => {
    const parts = props.prefix.split('/').slice(0, -1);

    return parts.map((name, i) => ({
        name: name || '(sans nom)',
        prefix: parts.slice(0, i + 1).join('/') + '/',
    }));
});
/** Un bucket peut contenir des sauvegardes : l'identité est redemandée, comme pour révéler une clé. */
const fetchFile = (key: string) =>
    secure(() =>
        window.location.assign(
            download(at.value, { query: { objet: key } }).url,
        ),
    );
</script>

<template>
    <PageHeader :title="bucket" :text="`Bucket de ${storage.name}`">
        <Button as-child variant="outline"
            ><Link :href="index()">Tous les buckets</Link></Button
        >
    </PageHeader>
    <Panel flush>
        <nav aria-label="Dossier ouvert" class="px-4 py-3.5 sm:px-5">
            <ol class="flex flex-wrap items-center gap-x-1.5 gap-y-1">
                <li
                    v-for="(c, i) in [
                        { name: 'Racine', prefix: '' },
                        ...crumbs,
                    ]"
                    :key="c.prefix"
                    class="flex min-w-0 items-center gap-1.5 text-[13px]"
                >
                    <ChevronRight
                        v-if="i"
                        class="size-3.5 shrink-0 text-muted-foreground"
                    />
                    <span
                        v-if="i === crumbs.length"
                        aria-current="page"
                        class="font-semibold [overflow-wrap:anywhere]"
                        >{{ c.name }}</span
                    >
                    <Link
                        v-else
                        :href="folder(c.prefix)"
                        class="inline-flex items-center font-medium [overflow-wrap:anywhere] text-brand underline-offset-4 hover:underline pointer-coarse:min-h-11"
                        >{{ c.name }}</Link
                    >
                </li>
            </ol>
        </nav>
        <ul v-if="count" class="divide-y border-t">
            <li v-for="f in page.folders" :key="f">
                <Link
                    :href="folder(f)"
                    class="flex min-h-11 items-center gap-3 px-4 py-3 outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5"
                >
                    <Folder
                        class="size-4.5 shrink-0 text-muted-foreground"
                        stroke-width="1.75"
                    />
                    <span
                        class="min-w-0 flex-1 font-medium [overflow-wrap:anywhere]"
                        ><span class="sr-only">Dossier </span
                        >{{ label(f) }}</span
                    >
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground"
                    />
                </Link>
            </li>
            <li
                v-for="o in page.objects"
                :key="o.key"
                class="flex items-center gap-3 px-4 py-3 sm:px-5"
            >
                <File
                    class="size-4.5 shrink-0 text-muted-foreground"
                    stroke-width="1.75"
                />
                <div class="min-w-0 flex-1">
                    <p class="[overflow-wrap:anywhere]">{{ label(o.key) }}</p>
                    <p class="text-xs text-muted-foreground tabular-nums">
                        <span class="whitespace-nowrap">{{
                            bytes(o.size)
                        }}</span>,
                        <span class="whitespace-nowrap">{{
                            date(o.modified_at)
                        }}</span>
                    </p>
                </div>
                <StatusTag v-if="o.archived" label="Archivé" tone="off" />
                <Button v-else as-child variant="ghost" size="icon-sm">
                    <a
                        :href="download(at, { query: { objet: o.key } }).url"
                        :aria-label="`Télécharger ${label(o.key)}`"
                        @click.prevent="fetchFile(o.key)"
                        ><Download
                    /></a>
                </Button>
            </li>
        </ul>
        <div
            v-if="loading && !count"
            class="grid grid-cols-1 gap-3 border-t px-4 py-4 sm:px-5"
        >
            <Skeleton v-for="n in 4" :key="n" class="h-9" />
        </div>
        <div v-else-if="error" class="grid gap-3 border-t p-4 sm:p-5">
            <Notice tone="danger" title="Lecture impossible">{{
                error
            }}</Notice>
            <Button
                variant="outline"
                size="sm"
                class="justify-self-start"
                @click="load(count > 0)"
                >Réessayer</Button
            >
        </div>
        <div v-else-if="!count" class="border-t">
            <EmptyState
                :icon="FolderOpen"
                :title="prefix ? 'Dossier vide' : 'Bucket vide'"
                text="Aucun fichier ici. Les fichiers s’ajoutent depuis tes applications ou chez ton fournisseur."
            />
        </div>
        <div
            v-if="count"
            class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 sm:px-5"
        >
            <p
                class="text-[13px] text-muted-foreground tabular-nums"
                role="status"
            >
                {{ plural(count, 'élément')
                }}{{ page.next ? ', liste incomplète' : '' }}
            </p>
            <Button
                v-if="page.next && !error"
                variant="outline"
                size="sm"
                :disabled="loading"
                @click="load(true)"
                ><Spinner v-if="loading" />Afficher la suite</Button
            >
        </div>
        <p class="sr-only" role="status">
            {{ loading ? 'Chargement du dossier' : '' }}
        </p>
    </Panel>
</template>
