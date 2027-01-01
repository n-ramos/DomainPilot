<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronDown, RefreshCw, Server } from '@lucide/vue';
import { reactive, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import SearchInput from '@/components/SearchInput.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { domainTab } from '@/lib/domain';
import { ago, dateTime, plural } from '@/lib/format';
import { errorMessage, json } from '@/lib/http';
import { index as connections, sync } from '@/routes/connections';
import { deployments } from '@/routes/servers';

type Service = {
    id: string;
    type: 'application' | 'compose';
    name: string;
    project: string;
    environment: string;
    status: string;
    domains: {
        host: string;
        path: string | null;
        port?: number | null;
        https: boolean;
        certificate: string | null;
        service: string | null;
    }[];
    server_id: string | null;
};
type Item = {
    id: number;
    name: string;
    platform: string;
    url: string;
    status: string;
    error: string | null;
    synced_at: string | null;
    version: string | null;
    capabilities: Record<string, { available: boolean; note?: string }> | null;
    nodes: { id: string | null; name: string; ip: string | null }[];
    services: Service[];
    conflicts: string[];
    linked: { domain_id: number; fqdn: string; service_id: string | null }[];
};
defineProps<{ servers: Item[] }>();

type Detail = {
    loading: boolean;
    error?: string;
    tracked?: boolean;
    deployments?: { id: string; title: string; status: string; at: string }[];
    compose?: string[];
};
const open = reactive<Record<string, Detail>>({});
const q = reactive<Record<number, string>>({});
const syncing = ref<number | null>(null);

async function toggle(server: Item, s: Service) {
    const key = `${server.id}:${s.id}`;

    if (open[key]) {
        delete open[key];

        return;
    }

    open[key] = { loading: true };

    try {
        const data = await json<Omit<Detail, 'loading'>>(
            deployments(server.id, { query: { type: s.type, id: s.id } }),
        );
        open[key] = { loading: false, ...data };
    } catch (e) {
        open[key] = { loading: false, error: errorMessage(e) };
    }
}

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
const STATUS: Record<string, string> = {
    done: 'active',
    running: 'running',
    error: 'error',
    idle: 'idle',
};
const list = (s: Item) => {
    const term = (q[s.id] ?? '').trim().toLowerCase();

    return s.services.filter((x) =>
        `${x.name} ${x.project} ${x.domains.map((d) => d.host).join(' ')}`
            .toLowerCase()
            .includes(term),
    );
};
const subtitle = (s: Item) =>
    [
        s.url.replace('https://', ''),
        s.version ? `${s.platform} ${s.version}` : null,
        `synchronisé ${ago(s.synced_at)}`,
    ]
        .filter(Boolean)
        .join(', ');
const linkedTo = (s: Item, service: Service, host: string) =>
    s.linked.find((l) => l.service_id === service.id && l.fqdn === host);
</script>

<template>
    <PageHeader
        title="Serveurs"
        text="Applications lues dans tes installations Dokploy et Coolify. Le proxy et les autres services ne sont jamais modifiés."
    >
        <Button v-if="servers.length" as-child variant="outline"
            ><Link :href="connections()">Gérer les connexions</Link></Button
        >
    </PageHeader>
    <Panel v-if="!servers.length">
        <EmptyState
            :icon="Server"
            title="Aucun serveur connecté"
            text="Ajoute l’adresse de ton Dokploy ou de ton Coolify et une clé d’API. DomainPilot commence par lire, sans rien changer."
        >
            <Button as-child
                ><Link :href="connections()">Connecter un serveur</Link></Button
            >
        </EmptyState>
    </Panel>
    <Panel
        v-for="s in servers"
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
                @click="refresh(s.id)"
                ><RefreshCw
                    :class="{ 'animate-spin': syncing === s.id }"
                />Synchroniser</Button
            >
        </template>
        <div
            v-if="s.error || s.conflicts.length"
            class="grid gap-3 px-4 pb-4 sm:px-5"
        >
            <Notice v-if="s.error" tone="danger">{{ s.error }}</Notice>
            <Notice
                v-if="s.conflicts.length"
                tone="warn"
                title="Routes en double"
                >Plusieurs services déclarent {{ s.conflicts.join(', ') }}.
                Corrige-le dans {{ s.platform }} : le proxy choisit l’une des
                deux.</Notice
            >
        </div>
        <div
            v-if="s.nodes.length"
            class="flex flex-wrap gap-2 px-4 pb-4 text-xs text-muted-foreground sm:px-5"
        >
            <span v-for="n in s.nodes" :key="n.id ?? 'local'"
                >{{ n.name }}
                <span class="font-mono">{{
                    n.ip ?? 'IP non communiquée'
                }}</span></span
            >
        </div>
        <div v-if="s.services.length > 8" class="px-4 pb-4 sm:px-5">
            <SearchInput
                v-model="q[s.id]"
                :label="`Rechercher sur ${s.name}`"
                placeholder="Application, projet, domaine…"
                class="sm:max-w-72"
            />
        </div>
        <ul v-if="s.services.length" class="divide-y border-t">
            <li v-for="x in list(s)" :key="x.id">
                <div class="flex items-start gap-3 px-4 py-3.5 sm:px-5">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold [overflow-wrap:anywhere]">
                            {{ x.name }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ x.project }}, {{ x.environment
                            }}{{ x.type === 'compose' ? ', Compose' : '' }}
                        </p>
                        <ul
                            v-if="x.domains.length"
                            class="mt-2 grid gap-1 text-[13px] pointer-coarse:gap-4"
                        >
                            <li
                                v-for="d in x.domains"
                                :key="d.host + d.path"
                                class="[overflow-wrap:anywhere]"
                            >
                                <Link
                                    v-if="linkedTo(s, x, d.host)"
                                    :href="
                                        domainTab(
                                            linkedTo(s, x, d.host)!.domain_id,
                                            'routes',
                                        )
                                    "
                                    class="tap font-medium text-brand underline-offset-4 hover:underline"
                                    >{{ d.host }}</Link
                                ><span v-else>{{ d.host }}</span><span
                                    class="text-xs text-muted-foreground"
                                    >{{
                                        d.path && d.path !== '/' ? d.path : ''
                                    }}
                                    {{
                                        d.port === undefined
                                            ? 'port non communiqué'
                                            : `vers le port ${d.port ?? 80}`
                                    }}{{ d.https ? ', HTTPS' : ', sans HTTPS'
                                    }}{{
                                        linkedTo(s, x, d.host)
                                            ? ''
                                            : ', non suivi ici'
                                    }}</span
                                >
                            </li>
                        </ul>
                    </div>
                    <StatusTag :value="STATUS[x.status] ?? 'unknown'" />
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        :aria-expanded="!!open[`${s.id}:${x.id}`]"
                        :aria-label="`Déploiements de ${x.name}`"
                        @click="toggle(s, x)"
                        ><ChevronDown
                            class="transition-transform"
                            :class="{ 'rotate-180': open[`${s.id}:${x.id}`] }"
                    /></Button>
                </div>
                <div
                    v-if="open[`${s.id}:${x.id}`]"
                    class="bg-muted/60 px-4 py-3.5 text-[13px] sm:px-5"
                >
                    <Skeleton
                        v-if="open[`${s.id}:${x.id}`].loading"
                        class="h-16"
                    />
                    <p
                        v-else-if="open[`${s.id}:${x.id}`].error"
                        class="text-danger"
                    >
                        {{ open[`${s.id}:${x.id}`].error }}
                    </p>
                    <template v-else>
                        <p
                            v-if="open[`${s.id}:${x.id}`].compose?.length"
                            class="mb-2 text-xs text-muted-foreground"
                        >
                            Services :
                            {{ open[`${s.id}:${x.id}`].compose?.join(', ') }}
                        </p>
                        <ul class="grid gap-2">
                            <li
                                v-for="d in open[`${s.id}:${x.id}`].deployments"
                                :key="d.id"
                                class="flex items-center justify-between gap-3"
                            >
                                <span class="min-w-0"
                                    ><span class="[overflow-wrap:anywhere]">{{
                                        d.title
                                    }}</span>
                                    <span
                                        class="text-xs whitespace-nowrap text-muted-foreground"
                                        >{{ dateTime(d.at) }}</span
                                    ></span
                                >
                                <StatusTag :value="d.status" />
                            </li>
                        </ul>
                        <p
                            v-if="!open[`${s.id}:${x.id}`].deployments?.length"
                            class="text-muted-foreground"
                        >
                            {{
                                open[`${s.id}:${x.id}`].tracked
                                    ? 'Aucun déploiement enregistré.'
                                    : `L’API de ${s.platform} ne communique pas les déploiements de ce type de service.`
                            }}
                        </p>
                    </template>
                </div>
            </li>
            <li
                v-if="!list(s).length"
                class="px-5 py-8 text-center text-[13px] text-muted-foreground"
            >
                Aucune application ne correspond.
            </li>
        </ul>
        <p v-else class="border-t px-5 py-6 text-[13px] text-muted-foreground">
            {{
                s.status === 'connected'
                    ? 'Aucune application sur ce serveur.'
                    : 'Aucun inventaire : corrige la connexion, puis synchronise.'
            }}
        </p>
        <p
            v-if="s.services.length"
            class="border-t px-4 py-3 text-xs text-muted-foreground sm:px-5"
        >
            {{ plural(s.services.length, 'service') }},
            {{ plural(s.linked.length, 'route suivie', 'routes suivies') }} par
            DomainPilot.
        </p>
    </Panel>
</template>
