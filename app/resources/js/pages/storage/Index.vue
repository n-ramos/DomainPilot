<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { ChevronRight, HardDrive, Plus, RefreshCw } from '@lucide/vue';
import { reactive, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import SearchInput from '@/components/SearchInput.vue';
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
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { secure } from '@/composables/useDialogs';
import { ago, date } from '@/lib/format';
import { index as connections, sync } from '@/routes/connections';
import { show, store } from '@/routes/storage';

type Item = {
    id: number;
    name: string;
    url: string;
    region: string | null;
    status: string;
    error: string | null;
    synced_at: string | null;
    buckets: {
        name: string;
        region: string | null;
        created_at: string | null;
    }[];
    can_create: boolean;
};
defineProps<{ storages: Item[] }>();

const q = reactive<Record<number, string>>({});
const list = (s: Item) =>
    s.buckets.filter((b) =>
        b.name.includes((q[s.id] ?? '').trim().toLowerCase()),
    );
const host = (s: Item) => s.url.replace('https://', '');
const subtitle = (s: Item) =>
    [host(s), s.region, `synchronisé ${ago(s.synced_at)}`]
        .filter(Boolean)
        .join(', ');
const detail = (b: Item['buckets'][number]) =>
    [b.region, b.created_at ? `créé le ${date(b.created_at)}` : null]
        .filter(Boolean)
        .join(', ');

const syncing = ref<number | null>(null);
const refresh = (id: number) =>
    router.post(
        sync(id).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (syncing.value = id),
            onFinish: () => (syncing.value = null),
        },
    );

const target = ref<Item | null>(null);
const form = useForm({ name: '' });

function open(s: Item) {
    form.reset();
    form.clearErrors();
    target.value = s;
}

const close = () => !form.processing && (target.value = null);
const create = () =>
    secure(() => {
        if (target.value && !form.processing) {
            form.submit(store(target.value.id), {
                preserveScroll: true,
                onSuccess: () => (target.value = null),
            });
        }
    });
</script>

<template>
    <PageHeader
        title="Stockage"
        text="Tes buckets compatibles S3. DomainPilot les lit et en crée à ta demande ; il ne supprime rien et n’ouvre aucun accès public."
    >
        <Button v-if="storages.length" as-child variant="outline"
            ><Link :href="connections()">Gérer les connexions</Link></Button
        >
    </PageHeader>
    <Panel v-if="!storages.length">
        <EmptyState
            :icon="HardDrive"
            title="Aucun stockage connecté"
            text="Ajoute le point d’accès de ton fournisseur et une paire de clés S3. Une clé en lecture suffit pour parcourir et télécharger."
        >
            <Button as-child
                ><Link :href="connections()"
                    >Connecter un stockage</Link
                ></Button
            >
        </EmptyState>
    </Panel>
    <Panel
        v-for="s in storages"
        :key="s.id"
        :title="s.name"
        :text="subtitle(s)"
        flush
    >
        <template #actions>
            <StatusTag :value="s.status" />
            <Button
                variant="outline"
                size="sm"
                :disabled="syncing === s.id"
                :aria-label="`Synchroniser ${s.name}`"
                @click="refresh(s.id)"
                ><RefreshCw
                    :class="{ 'animate-spin': syncing === s.id }"
                /><span class="max-sm:hidden">Synchroniser</span></Button
            >
            <Button
                v-if="s.can_create"
                size="sm"
                :aria-label="`Créer un bucket sur ${s.name}`"
                @click="open(s)"
                ><Plus />Créer un bucket</Button
            >
        </template>
        <div v-if="s.error" class="px-4 pb-4 sm:px-5">
            <Notice tone="danger">{{ s.error }}</Notice>
        </div>
        <div v-if="s.buckets.length > 8" class="px-4 pb-4 sm:px-5">
            <SearchInput
                v-model="q[s.id]"
                :label="`Rechercher un bucket sur ${s.name}`"
                placeholder="Nom du bucket…"
                class="sm:max-w-72"
            />
        </div>
        <ul v-if="s.buckets.length" class="divide-y border-t">
            <li v-for="b in list(s)" :key="b.name">
                <Link
                    :href="show({ connection: s.id, bucket: b.name })"
                    class="flex min-h-11 items-center gap-3 px-4 py-3.5 outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5"
                >
                    <span class="min-w-0 flex-1">
                        <span
                            class="block font-semibold [overflow-wrap:anywhere]"
                            >{{ b.name }}</span
                        >
                        <span
                            v-if="detail(b)"
                            class="block text-xs text-muted-foreground"
                            >{{ detail(b) }}</span
                        >
                    </span>
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground"
                    />
                </Link>
            </li>
            <li
                v-if="!list(s).length"
                class="px-5 py-8 text-center text-[13px] text-muted-foreground"
            >
                Aucun bucket ne correspond.
            </li>
        </ul>
        <p v-else class="border-t px-5 py-6 text-[13px] text-muted-foreground">
            {{
                s.status === 'connected'
                    ? 'Aucun bucket sur ce compte.'
                    : 'Aucun bucket lu : corrige la connexion, puis synchronise.'
            }}
        </p>
    </Panel>

    <Dialog :open="target !== null" @update:open="(on) => !on && close()">
        <DialogContent v-if="target" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Créer un bucket privé</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >Sur « {{ target.name }} » ({{ host(target) }}), région
                    {{ target.region ?? 'us-east-1' }}. Le nom et la région ne
                    se changent plus ensuite, et DomainPilot ne supprime pas de
                    bucket. Ton fournisseur peut facturer le
                    stockage.</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-5" @submit.prevent="create">
                <Field
                    v-slot="f"
                    label="Nom du bucket"
                    hint="Unique chez ton fournisseur, visible dans les adresses. Minuscules, chiffres et tirets."
                    :error="form.errors.name"
                >
                    <Input
                        v-bind="f"
                        v-model="form.name"
                        class="font-mono"
                        minlength="3"
                        maxlength="63"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        enterkeyhint="go"
                        required
                    />
                </Field>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        @click="close"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="form.processing"
                        ><Spinner v-if="form.processing" />Créer le
                        bucket</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
