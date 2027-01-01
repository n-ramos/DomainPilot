<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Ellipsis, KeyRound, RefreshCw, Route, Unlink } from '@lucide/vue';
import { ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import Segmented from '@/components/Segmented.vue';
import StatusTag from '@/components/StatusTag.vue';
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
import { Skeleton } from '@/components/ui/skeleton';
import { confirm, secure } from '@/composables/useDialogs';
import { domainTab } from '@/lib/domain';
import { ENVIRONMENTS, PLATFORMS } from '@/lib/format';
import { errorMessage, json } from '@/lib/http';
import { detach, environment, redeploy } from '@/routes/hosts';
import { apply } from '@/routes/hosts/environment';
import { edit } from '@/routes/wizard';
import type { DomainPage, Host } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();
const ids = (h: Host) => ({ domain: props.domain.id, host: h.id });

function describe(h: Host): string {
    if (h.redirect_to) {
        return `Alias de ${h.redirect_to}, redirection faite par l’application`;
    }

    if (h.target in PLATFORMS) {
        return [
            h.service_label,
            h.compose_service,
            h.port ? `port ${h.port}` : null,
            h.path && h.path !== '/' ? h.path : null,
        ]
            .filter(Boolean)
            .join(' · ');
    }

    return h.target === 'external'
        ? (h.address ?? 'Destination externe')
        : 'Sans destination';
}

// --- détacher
const detaching = ref<Host | null>(null);
const remote = ref(false);

function askDetach(h: Host) {
    detaching.value = h;
    remote.value = false;
}

async function runDetach() {
    const h = detaching.value;

    if (!h) {
        return;
    }

    detaching.value = null;
    await secure(() =>
        router.post(
            detach(ids(h)).url,
            { remote: remote.value },
            { preserveScroll: true },
        ),
    );
}

async function runRedeploy(h: Host) {
    if (
        await confirm({
            title: `Redéployer ${h.service_label} ?`,
            text: `Seule cette application redémarre, sur ${h.server}. Les autres applications ne sont pas touchées.`,
            action: 'Redéployer',
        })
    ) {
        await secure(() => router.post(redeploy(ids(h)).url));
    }
}

// --- variables
type EnvDiff = {
    rows: {
        key: string;
        before: string | null;
        after: string | null;
        changed: boolean;
    }[];
    fingerprint: string;
};
const envHost = ref<Host | null>(null);
const keys = ref<string[]>([]);
const diff = ref<EnvDiff | null>(null);
const envError = ref('');
const loading = ref(false);
const withRedeploy = ref(false);

function openEnv(h: Host) {
    envHost.value = h;
    keys.value = (props.env_keys ?? []).map((k) => k.key);
    diff.value = null;
    envError.value = '';
    withRedeploy.value = false;
}

const pick = (key: string, on: boolean | 'indeterminate') =>
    (keys.value = on
        ? [...keys.value, key]
        : keys.value.filter((k) => k !== key));

async function compare() {
    if (!envHost.value) {
        return;
    }

    loading.value = true;
    envError.value = '';

    try {
        diff.value = await json<EnvDiff>(environment(ids(envHost.value)), {
            keys: keys.value,
        });
    } catch (e) {
        envError.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function applyEnv() {
    const h = envHost.value;
    const d = diff.value;

    if (!h || !d) {
        return;
    }

    envHost.value = null;
    await secure(() =>
        router.post(apply(ids(h)).url, {
            keys: keys.value,
            fingerprint: d.fingerprint,
            redeploy: withRedeploy.value,
        }),
    );
}
</script>

<template>
    <Panel
        title="Routes"
        text="Une route relie un nom à une application de ton serveur ou à une adresse externe. Le proxy reste géré par le serveur."
    >
        <template #actions>
            <Button v-if="can.own" as-child variant="outline"
                ><Link :href="edit(domain.id)"
                    >Ajouter ou modifier</Link
                ></Button
            >
        </template>
        <Row
            v-for="h in hosts"
            :key="h.id"
            :title="h.fqdn"
            :text="describe(h)"
            class="max-sm:[&>div:last-child]:w-full"
        >
            <StatusTag
                v-if="h.environment !== 'production'"
                :label="ENVIRONMENTS[h.environment] ?? h.environment"
                tone="off"
            />
            <StatusTag
                v-if="h.target !== 'none' && h.proxied !== null"
                :label="h.proxied ? 'Via Cloudflare' : 'Accès direct'"
                :tone="h.proxied ? 'ok' : 'warn'"
            />
            <span class="text-[13px] text-muted-foreground">{{
                h.server ?? (h.target === 'external' ? 'Externe' : '')
            }}</span>
            <DropdownMenu v-if="can.own">
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        class="ml-auto"
                        :aria-label="`Actions pour ${h.fqdn}`"
                        ><Ellipsis
                    /></Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-56">
                    <template v-if="h.target in PLATFORMS && !h.redirect_to">
                        <DropdownMenuItem
                            v-if="env_keys?.length"
                            @select="openEnv(h)"
                            ><KeyRound />Variables de
                            l’application</DropdownMenuItem
                        >
                        <DropdownMenuItem @select="runRedeploy(h)"
                            ><RefreshCw />Redéployer</DropdownMenuItem
                        >
                        <DropdownMenuSeparator />
                    </template>
                    <DropdownMenuItem
                        variant="destructive"
                        @select="askDetach(h)"
                        ><Unlink />Détacher</DropdownMenuItem
                    >
                </DropdownMenuContent>
            </DropdownMenu>
        </Row>
        <EmptyState
            v-if="!hosts.length"
            :icon="Route"
            title="Aucune route"
            text="Le domaine est réservé sans site. Associe une application quand elle est prête."
        />
        <Notice v-else class="mt-5">
            Les routes web sont distinctes des entrées DNS de messagerie. Pour
            changer une adresse IP, passe par la
            <Link
                :href="domainTab(domain.id, 'zone')"
                class="font-semibold underline underline-offset-4"
                >zone DNS</Link
            >.
        </Notice>
    </Panel>

    <Dialog
        :open="detaching !== null"
        @update:open="(o) => !o && (detaching = null)"
    >
        <DialogContent v-if="detaching" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="pr-8 leading-snug"
                    >Détacher {{ detaching.fqdn }} ?</DialogTitle
                >
                <DialogDescription class="leading-relaxed"
                    >L’application et l’entrée DNS sont
                    conservées.</DialogDescription
                >
            </DialogHeader>
            <Segmented
                v-if="detaching.target in PLATFORMS && detaching.remote_id"
                v-model="remote"
                label="Portée"
                class="w-fit"
                :options="[
                    { value: false, label: 'Ici seulement' },
                    {
                        value: true,
                        label: `Aussi dans ${PLATFORMS[detaching.target]}`,
                    },
                ]"
            />
            <Notice v-if="remote" tone="warn"
                >{{ detaching.fqdn }} ne répondra plus sur
                {{ detaching.service_label
                }}{{
                    detaching.target === 'coolify'
                        ? ' après son prochain déploiement'
                        : ''
                }}. Les autres routes de cette application ne changent
                pas.</Notice
            >
            <Notice v-else
                >La route disparaît de DomainPilot. Rien ne change
                ailleurs.</Notice
            >
            <DialogFooter>
                <Button variant="outline" @click="detaching = null"
                    >Annuler</Button
                >
                <Button variant="destructive" @click="runDetach">{{
                    remote
                        ? `Retirer la route de ${PLATFORMS[detaching.target]}`
                        : 'Détacher ici'
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="envHost !== null"
        @update:open="(o) => !o && (envHost = null)"
    >
        <DialogContent v-if="envHost" class="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle class="pr-8 leading-snug"
                    >Variables de {{ envHost.service_label }}</DialogTitle
                >
                <DialogDescription class="leading-relaxed"
                    >Seules les variables cochées sont écrites. Les autres
                    restent telles quelles et les secrets ne s’affichent
                    pas.</DialogDescription
                >
            </DialogHeader>
            <ul class="divide-y rounded-md border">
                <li
                    v-for="k in env_keys ?? []"
                    :key="k.key"
                    class="grid gap-1.5 px-3.5 py-2.5"
                >
                    <label
                        class="flex min-w-0 items-center gap-3 font-mono text-xs"
                        ><Checkbox
                            :model-value="keys.includes(k.key)"
                            :disabled="!!diff"
                            @update:model-value="pick(k.key, $event)"
                        /><span class="break-all">{{ k.key }}</span></label
                    >
                    <p
                        v-for="r in (diff?.rows ?? []).filter(
                            (r) => r.key === k.key,
                        )"
                        :key="r.key"
                        class="pl-7 font-mono text-xs break-all text-muted-foreground"
                    >
                        <template v-if="r.changed"
                            >{{ r.before ?? 'absente' }} →
                            <span class="text-brand">{{
                                r.after
                            }}</span></template
                        ><template v-else>inchangée</template>
                    </p>
                </li>
            </ul>
            <Skeleton v-if="loading" class="h-10" />
            <Notice v-if="envError" tone="danger">{{ envError }}</Notice>
            <label v-if="diff" class="flex items-center gap-3 text-[13px]"
                ><Checkbox v-model="withRedeploy" />Redéployer l’application
                pour les prendre en compte</label
            >
            <DialogFooter>
                <Button
                    variant="outline"
                    @click="diff ? (diff = null) : (envHost = null)"
                    >{{ diff ? 'Revoir la sélection' : 'Annuler' }}</Button
                >
                <Button
                    v-if="!diff"
                    :disabled="!keys.length || loading"
                    @click="compare"
                    >Comparer avec {{ PLATFORMS[envHost.target] }}</Button
                >
                <Button
                    v-else
                    :disabled="!diff.rows.some((r) => r.changed)"
                    @click="applyEnv"
                    >{{
                        diff.rows.some((r) => r.changed)
                            ? 'Écrire ces variables'
                            : 'Rien à changer'
                    }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
