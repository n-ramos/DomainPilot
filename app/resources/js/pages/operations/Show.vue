<script setup lang="ts">
import { Link, router, usePoll } from '@inertiajs/vue3';
import {
    Check,
    CircleDashed,
    Clock,
    Minus,
    RotateCw,
    TriangleAlert,
    X,
} from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import DiffList from '@/components/zone/DiffList.vue';
import { confirm, secure } from '@/composables/useDialogs';
import { domainTab } from '@/lib/domain';
import { ago, dateTime, duration, money } from '@/lib/format';
import { show as domainShow } from '@/routes/domains';
import { approve, cancel, resume } from '@/routes/operations';
import type { DnsChange, DnsRecord } from '@/types';

type Step = {
    id: number;
    key: string;
    label: string;
    detail: string | null;
    status: string;
    message: string | null;
    attempts: number;
    next_attempt_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    output: {
        confirmable?: boolean;
        needs_import?: boolean;
        diff?: DnsChange[];
        diff_hash?: string;
        copy?: DnsRecord[];
        ds?: unknown;
        nameservers?: string[];
        lost?: DnsRecord[];
    };
};
const props = defineProps<{
    operation: {
        id: string;
        title: string;
        type: string;
        status: string;
        price: string | null;
        currency: string | null;
        created_at: string;
        approved_at: string | null;
        finished_at: string | null;
    };
    domain: { id: number; unicode: string } | null;
    can: { own: boolean };
    steps: Step[];
}>();

const live = computed(() =>
    ['queued', 'running', 'waiting'].includes(props.operation.status),
);
/** Une opération arrêtée ou terminée n'accepte plus aucune action sur ses étapes. */
const resumable = computed(() =>
    ['failed', 'action_required', 'waiting'].includes(props.operation.status),
);
/** Une étape peut attendre un accord pendant qu'une autre suit son cours. */
const expected = computed(
    () =>
        resumable.value &&
        props.steps.some((s) => s.status === 'action_required'),
);
const { start, stop } = usePoll(
    2500,
    { only: ['operation', 'steps'] },
    { autoStart: false },
);
watch(live, (on) => (on ? start() : stop()), { immediate: true });

const offline = ref(false);
const listeners = [
    router.on('networkError', () => {
        offline.value = true;
    }),
    router.on('success', () => {
        offline.value = false;
    }),
];
onUnmounted(() => listeners.forEach((off) => off()));

const done = computed(
    () =>
        props.steps.filter((s) => ['succeeded', 'skipped'].includes(s.status))
            .length,
);
const busy = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
};
const retry = (step?: Step) =>
    secure(() =>
        router.post(
            resume({ operation: props.operation.id, step: step?.id }).url,
            {},
            options,
        ),
    );
const accept = (step: Step) =>
    secure(() =>
        router.post(
            approve({ operation: props.operation.id, step: step.id }).url,
            step.output.diff_hash ? { hash: step.output.diff_hash } : {},
            options,
        ),
    );

async function halt() {
    if (
        await confirm({
            title: 'Arrêter cette opération ?',
            text: 'Les étapes restantes ne seront pas exécutées. Ce qui a réussi reste en place et rien n’est annulé.',
            action: 'Arrêter',
            destructive: true,
        })
    ) {
        router.post(cancel(props.operation.id).url, {}, options);
    }
}

const icon = (status: string) =>
    ({
        succeeded: Check,
        skipped: Minus,
        cancelled: Minus,
        failed: X,
        action_required: TriangleAlert,
        waiting: Clock,
    })[status] ?? CircleDashed;
const tone = (status: string) =>
    ({
        succeeded: 'bg-mint text-brand',
        failed: 'bg-danger-soft text-danger',
        action_required: 'bg-warn-soft text-warn',
        waiting: 'bg-info-soft text-info',
        running: 'bg-info-soft text-info',
    })[status] ?? 'bg-muted text-muted-foreground';
/** Le DS complet est un objet : seules ses valeurs utiles sont à recopier. */
const dsText = (ds: unknown): string | null =>
    typeof ds === 'string'
        ? ds
        : ds && typeof ds === 'object'
          ? Object.entries(ds)
                .map(([k, v]) => `${k} : ${String(v)}`)
                .join('\n')
          : null;
const record = (r: DnsRecord) =>
    [r.type, r.name, r.priority, r.content]
        .filter((v) => v !== null && v !== undefined)
        .join(' ');
</script>

<template>
    <div class="mx-auto flex w-full max-w-[860px] flex-col gap-5">
        <PageHeader
            :title="operation.title"
            :text="`Lancée le ${dateTime(operation.created_at)}${operation.finished_at ? `, durée ${duration(operation.created_at, operation.finished_at)}` : ''}${operation.price ? `, commande ${money(operation.price, operation.currency ?? 'EUR')}` : ''}`"
        >
            <template #tag><StatusTag :value="operation.status" /></template>
            <Button v-if="domain" as-child variant="outline"
                ><Link :href="domainShow(domain.id)"
                    >Ouvrir la fiche</Link
                ></Button
            >
        </PageHeader>

        <Notice
            v-if="offline"
            tone="warn"
            role="status"
            title="Connexion perdue"
            >Ce suivi montre le dernier état connu. Il se remettra à jour dès
            que le serveur répondra.</Notice
        >
        <Notice
            v-else-if="expected"
            tone="warn"
            title="Une action de ta part est attendue"
            >Le reste a continué autant que possible. Termine l’étape signalée,
            la suite reprendra.</Notice
        >
        <Notice v-else-if="live" tone="info"
            >L’opération continue en arrière-plan : tu peux quitter cette
            page.</Notice
        >
        <Notice
            v-else-if="operation.status === 'failed'"
            tone="danger"
            title="Une étape a échoué"
            >Les étapes réussies sont conservées et ne seront pas
            rejouées.</Notice
        >
        <Notice
            v-else-if="operation.status === 'succeeded'"
            tone="ok"
            title="Tout est en place"
            >Le détail reste consultable ici et dans le journal.</Notice
        >

        <Panel
            :title="`${done} étape${done > 1 ? 's' : ''} sur ${steps.length}`"
        >
            <template v-if="can.own" #actions>
                <Button
                    v-if="resumable"
                    variant="outline"
                    size="sm"
                    :disabled="busy"
                    @click="retry()"
                    ><RotateCw />Reprendre</Button
                >
                <Button
                    v-if="
                        !['running', 'succeeded', 'cancelled'].includes(
                            operation.status,
                        )
                    "
                    variant="ghost"
                    size="sm"
                    :disabled="busy"
                    @click="halt"
                    >Arrêter</Button
                >
            </template>
            <div
                class="mb-2 h-1.5 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-label="Avancement"
                :aria-valuenow="done"
                aria-valuemin="0"
                :aria-valuemax="steps.length"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width]"
                    :style="{ width: `${(100 * done) / steps.length}%` }"
                />
            </div>
            <ol class="divide-y" aria-live="polite">
                <li
                    v-for="s in steps"
                    :key="s.id"
                    class="flex gap-3.5 py-4 last:pb-0"
                >
                    <span
                        class="grid size-7 shrink-0 place-items-center rounded-full"
                        :class="tone(s.status)"
                    >
                        <Spinner
                            v-if="s.status === 'running'"
                            class="size-3.5"
                        />
                        <component
                            :is="icon(s.status)"
                            v-else
                            class="size-3.5"
                            stroke-width="2.25"
                        />
                    </span>
                    <div class="grid min-w-0 flex-1 gap-2">
                        <div
                            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                        >
                            <p class="font-medium [overflow-wrap:anywhere]">
                                {{ s.label }}
                            </p>
                            <StatusTag
                                v-bind="
                                    s.status === 'pending'
                                        ? {
                                              label: 'À venir',
                                              tone: 'off' as const,
                                          }
                                        : { value: s.status }
                                "
                            />
                        </div>
                        <p
                            v-if="s.message ?? s.detail"
                            class="text-[13px] leading-relaxed [overflow-wrap:anywhere]"
                            :class="
                                s.status === 'failed'
                                    ? 'text-danger'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{ s.message ?? s.detail
                            }}<template
                                v-if="
                                    s.next_attempt_at && s.status === 'waiting'
                                "
                            >
                                Nouvel essai
                                {{ ago(s.next_attempt_at) }}.</template
                            >
                        </p>
                        <template v-if="s.status === 'action_required'">
                            <DiffList
                                v-if="s.output.diff?.length"
                                :changes="s.output.diff"
                            />
                            <ul
                                v-for="(list, key) in {
                                    copy: s.output.copy,
                                    lost: s.output.lost,
                                }"
                                v-show="list?.length"
                                :key="key"
                                class="grid gap-2"
                            >
                                <li
                                    v-for="r in list ?? []"
                                    :key="record(r)"
                                    class="flex items-center gap-2 rounded-md bg-muted p-2 pl-3.5"
                                >
                                    <code
                                        class="min-w-0 flex-1 font-mono text-xs break-all"
                                        >{{ record(r) }}</code
                                    >
                                    <CopyButton
                                        :value="r.content"
                                        :name="`la valeur ${r.type} de ${r.name}`"
                                    />
                                </li>
                            </ul>
                            <ul
                                v-if="s.output.nameservers?.length"
                                class="grid gap-2"
                            >
                                <li
                                    v-for="n in s.output.nameservers"
                                    :key="n"
                                    class="flex items-center gap-2 rounded-md bg-muted p-2 pl-3.5"
                                >
                                    <code
                                        class="min-w-0 flex-1 font-mono text-xs break-all"
                                        >{{ n }}</code
                                    >
                                    <CopyButton :value="n" :name="n" />
                                </li>
                            </ul>
                            <div
                                v-if="dsText(s.output.ds)"
                                class="flex items-start gap-2 rounded-md bg-muted p-2 pl-3.5"
                            >
                                <code
                                    class="min-w-0 flex-1 py-1 font-mono text-xs break-all whitespace-pre-wrap"
                                    >{{ dsText(s.output.ds) }}</code
                                >
                                <CopyButton
                                    :value="dsText(s.output.ds)!"
                                    name="l’enregistrement DS"
                                />
                            </div>
                        </template>
                        <div
                            v-if="
                                can.own &&
                                resumable &&
                                ['failed', 'action_required'].includes(s.status)
                            "
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                v-if="s.output.diff_hash"
                                size="sm"
                                :disabled="busy"
                                @click="accept(s)"
                                >{{
                                    s.key === 'purchase'
                                        ? 'Commander à ces conditions'
                                        : 'Approuver ces changements'
                                }}</Button
                            >
                            <Button
                                v-else-if="s.output.confirmable"
                                size="sm"
                                :disabled="busy"
                                @click="accept(s)"
                                >C’est fait, continuer</Button
                            >
                            <Button
                                v-else-if="s.output.needs_import && domain"
                                as-child
                                size="sm"
                                ><Link :href="domainTab(domain.id, 'zone')"
                                    >Importer la zone actuelle</Link
                                ></Button
                            >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="retry(s)"
                                >{{
                                    s.status === 'failed'
                                        ? 'Réessayer cette étape'
                                        : 'Revérifier'
                                }}</Button
                            >
                        </div>
                    </div>
                </li>
            </ol>
        </Panel>
    </div>
</template>
