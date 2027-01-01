<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import Segmented from '@/components/Segmented.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { confirm, secure } from '@/composables/useDialogs';
import { ago, plural } from '@/lib/format';
import * as channels from '@/routes/channels';
import { index as mail, test as testMail } from '@/routes/mail';
import * as probes from '@/routes/probes';
import * as projects from '@/routes/projects';
import { sender as updateSender } from '@/routes/workspace';

type Project = {
    id: number;
    name: string;
    client: string | null;
    domains_count: number;
};
const props = defineProps<{
    channels: {
        id: number;
        type: 'mail' | 'webhook';
        label: string;
        enabled: boolean;
        target: string;
        last_sent_at: string | null;
        last_error: string | null;
        duplicate: boolean;
    }[];
    senders: {
        id: number;
        domain_id: number;
        fqdn: string;
        from_address: string | null;
        from_name: string | null;
        has_key: boolean;
    }[];
    sender: number | null;
    sending: boolean;
    delay: number;
    probes: { id: number; name: string; last_seen_at: string | null }[];
    projects: Project[];
    members: { id: number; name: string; email: string; role: string }[];
}>();

const scroll = { preserveScroll: true };
const user = computed(() => usePage().props.auth.user);
const sender = useForm({
    sender: props.sender,
    from_address: '',
    from_name: '',
    delay: props.delay,
});
const chosen = computed(() =>
    props.senders.find((s) => s.id === sender.sender),
);
watch(
    chosen,
    (s) => {
        sender.from_address = s ? (s.from_address ?? `alertes@${s.fqdn}`) : '';
        sender.from_name = s?.from_name ?? '';
    },
    { immediate: true },
);
/** Rien à enregistrer : le bouton laisse la place à l'envoi d'essai. */
const saved = computed(
    () =>
        props.sending &&
        sender.sender === props.sender &&
        sender.from_address === chosen.value?.from_address &&
        (sender.from_name || null) === chosen.value.from_name &&
        sender.delay === props.delay,
);
const saveSender = () => secure(() => sender.submit(updateSender(), scroll));
const testing = ref(false);
const adding = ref(false);
const channel = useForm({
    type: 'mail' as 'mail' | 'webhook',
    label: '',
    to: '',
    url: '',
});
const probe = useForm({ name: '' });
const project = useForm({ name: '', client: '' });
const editing = ref<number | null>(null);

async function stopSending() {
    if (
        await confirm({
            title: 'Couper les alertes par email ?',
            text: 'Les alertes restent dans la cloche et sur tes appareils. La clé d’envoi est conservée.',
            action: 'Couper',
        })
    ) {
        await secure(() =>
            router.put(
                updateSender().url,
                { sender: null },
                { ...scroll, onSuccess: () => (sender.sender = null) },
            ),
        );
    }
}

const testSender = () =>
    chosen.value &&
    router.post(
        testMail({ domain: chosen.value.domain_id, mail: chosen.value.id }).url,
        { to: user.value.email, nonce: crypto.randomUUID() },
        {
            ...scroll,
            onStart: () => (testing.value = true),
            onFinish: () => (testing.value = false),
        },
    );

const addChannel = () =>
    secure(() =>
        channel.submit(channels.store(), {
            ...scroll,
            onSuccess: () => {
                channel.reset();
                adding.value = false;
            },
        }),
    );
const addProbe = () =>
    secure(() =>
        probe.submit(probes.store(), {
            ...scroll,
            onSuccess: () => probe.reset(),
        }),
    );

function saveProject() {
    const route = editing.value
        ? projects.update(editing.value)
        : projects.store();
    project.submit(route, {
        ...scroll,
        onSuccess: () => {
            project.reset();
            editing.value = null;
        },
    });
}

function editProject(p: Project) {
    editing.value = p.id;
    project.name = p.name;
    project.client = p.client ?? '';
    document.querySelector<HTMLElement>('[data-projet-nom]')?.focus();
}

async function remove(
    kind: 'channel' | 'probe' | 'project',
    id: number,
    name: string,
) {
    const text = {
        channel: 'Les alertes ne partiront plus vers ce canal.',
        probe: 'Son jeton cessera de fonctionner immédiatement.',
        project:
            'Ses domaines sont conservés, sans projet. Les membres du projet perdent leur accès.',
    }[kind];
    const route = {
        channel: channels.destroy,
        probe: probes.destroy,
        project: projects.destroy,
    }[kind](id);

    if (
        await confirm({
            title: `Supprimer « ${name} » ?`,
            text,
            action: 'Supprimer',
            destructive: true,
        })
    ) {
        const run = () => router.delete(route.url, scroll);
        await (kind === 'project' ? run() : secure(run));
    }
}
</script>

<template>
    <Head title="Espace de travail" />
    <Panel
        title="Alertes par email"
        :text="
            sending
                ? `Ce que tu n’as pas lu au bout de ${props.delay} minutes part à ${user.email}.`
                : `Active l’envoi pour recevoir à ${user.email} ce que tu n’as pas lu.`
        "
    >
        <template #actions>
            <StatusTag
                :label="sending ? 'Actives' : 'Coupées'"
                :tone="sending ? 'ok' : 'off'"
            />
        </template>
        <form
            v-if="senders.length"
            class="grid gap-4"
            @submit.prevent="saveSender"
        >
            <Field
                v-slot="f"
                label="Envoyer depuis"
                :error="sender.errors.sender"
            >
                <SelectBox
                    v-bind="f"
                    v-model="sender.sender"
                    :options="[
                        {
                            value: null,
                            label: 'Choisis un domaine vérifié',
                            disabled: true,
                        },
                        ...senders.map((s) => ({
                            value: s.id,
                            label: s.fqdn,
                        })),
                    ]"
                />
            </Field>
            <div v-if="chosen" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field
                    v-slot="f"
                    label="Adresse d’envoi"
                    hint="Elle n’a pas besoin d’exister : elle sert seulement à envoyer."
                    :error="sender.errors.from_address"
                >
                    <Input
                        v-bind="f"
                        v-model="sender.from_address"
                        type="email"
                        required
                    />
                </Field>
                <Field
                    v-slot="f"
                    label="Nom affiché"
                    hint="Le nom que tu verras dans ta boîte de réception."
                    optional
                    :error="sender.errors.from_name"
                >
                    <Input
                        v-bind="f"
                        v-model="sender.from_name"
                        maxlength="80"
                        placeholder="DomainPilot"
                    />
                </Field>
            </div>
            <Field
                v-if="chosen"
                v-slot="f"
                label="Attendre avant l’envoi"
                hint="Rien ne part si tu as lu l’alerte dans l’application entre-temps."
                :error="sender.errors.delay"
            >
                <SelectBox
                    v-bind="f"
                    v-model="sender.delay"
                    :options="[
                        { value: 5, label: '5 minutes' },
                        { value: 15, label: '15 minutes' },
                        { value: 30, label: '30 minutes' },
                        { value: 60, label: '1 heure' },
                    ]"
                />
            </Field>
            <p
                v-if="chosen && !chosen.has_key"
                class="text-xs leading-relaxed text-muted-foreground"
            >
                DomainPilot créera chez Resend une clé limitée à
                {{ chosen.fqdn }}. Les clés de tes applications ne changent pas.
            </p>
            <div class="flex flex-wrap justify-end gap-2">
                <Button
                    v-if="sending"
                    type="button"
                    variant="ghost"
                    :disabled="sender.processing"
                    @click="stopSending"
                    >Couper</Button
                >
                <Button
                    v-if="saved"
                    type="button"
                    variant="outline"
                    :disabled="testing"
                    @click="testSender"
                    ><Spinner v-if="testing" />M’envoyer un test</Button
                >
                <Button
                    v-else
                    type="submit"
                    :disabled="!chosen || sender.processing"
                    ><Spinner v-if="sender.processing" />{{
                        sending ? 'Enregistrer' : 'Activer les alertes'
                    }}</Button
                >
            </div>
        </form>
        <Notice v-else tone="warn">
            Aucun domaine vérifié chez Resend. Active l’envoi sur l’un de tes
            domaines dans
            <Link
                :href="mail()"
                class="font-medium underline underline-offset-4"
                >Messagerie</Link
            >, puis reviens ici.
        </Notice>
    </Panel>

    <Panel
        title="Autres destinataires"
        text="Facultatif : prévient tout de suite, sans délai, une autre personne ou un webhook."
    >
        <template v-if="!adding" #actions>
            <Button variant="outline" @click="adding = true"
                ><Plus />Ajouter un canal</Button
            >
        </template>
        <Row
            v-for="c in props.channels"
            :key="c.id"
            :title="c.label"
            :text="`${c.type === 'mail' ? 'Email' : 'Webhook'} vers ${c.target}, dernier envoi ${ago(c.last_sent_at)}`"
        >
            <template v-if="c.last_error || c.duplicate" #detail>
                <p v-if="c.last_error" class="mt-1 text-xs text-danger">
                    {{ c.last_error }}
                </p>
                <p v-if="c.duplicate" class="mt-1 text-xs text-warn">
                    En double : cette adresse reçoit déjà les alertes non lues.
                    Ce canal lui écrit tout de suite, sans attendre. Tu peux le
                    supprimer.
                </p>
            </template>
            <Switch
                :model-value="c.enabled"
                :aria-label="`Activer ${c.label}`"
                @update:model-value="
                    router.post(channels.toggle(c.id).url, {}, scroll)
                "
            />
            <Button
                variant="outline"
                size="sm"
                :aria-label="`Tester ${c.label}`"
                @click="router.post(channels.test(c.id).url, {}, scroll)"
                >Tester</Button
            >
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Supprimer ${c.label}`"
                @click="remove('channel', c.id, c.label)"
                ><Trash2
            /></Button>
        </Row>
        <p
            v-if="!props.channels.length && !adding"
            class="text-[13px] text-muted-foreground"
        >
            Aucun autre destinataire.
        </p>
        <form
            v-if="adding"
            class="grid gap-4"
            :class="{ 'mt-5 border-t pt-5': props.channels.length }"
            @submit.prevent="addChannel"
        >
            <Segmented
                v-model="channel.type"
                label="Type de canal"
                class="w-fit"
                :options="[
                    { value: 'mail', label: 'Email' },
                    { value: 'webhook', label: 'Webhook signé' },
                ]"
            />
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field v-slot="f" label="Nom" :error="channel.errors.label">
                    <Input
                        v-bind="f"
                        v-model="channel.label"
                        v-focus
                        maxlength="60"
                        required
                    />
                </Field>
                <Field
                    v-if="channel.type === 'mail'"
                    v-slot="f"
                    label="Destinataire"
                    :error="channel.errors.to"
                >
                    <Input
                        v-bind="f"
                        v-model="channel.to"
                        type="email"
                        required
                    />
                </Field>
                <Field
                    v-else
                    v-slot="f"
                    label="Adresse HTTPS"
                    :error="channel.errors.url"
                >
                    <Input
                        v-bind="f"
                        v-model="channel.url"
                        type="url"
                        required
                    />
                </Field>
            </div>
            <div class="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    @click="
                        adding = false;
                        channel.reset();
                    "
                    >Annuler</Button
                >
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="channel.processing"
                    >Ajouter le canal</Button
                >
            </div>
        </form>
    </Panel>

    <Panel
        title="Projets"
        text="Un projet regroupe des domaines et ouvre l’accès à ses membres."
    >
        <Row
            v-for="p in props.projects"
            :key="p.id"
            :title="p.name"
            :text="`${p.client ? `${p.client}, ` : ''}${plural(p.domains_count, 'domaine')}`"
        >
            <Button
                variant="outline"
                size="sm"
                :aria-label="`Modifier ${p.name}`"
                @click="editProject(p)"
                >Modifier</Button
            >
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Supprimer ${p.name}`"
                @click="remove('project', p.id, p.name)"
                ><Trash2
            /></Button>
        </Row>
        <form
            class="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
            :class="{ 'mt-5 border-t pt-5': props.projects.length }"
            @submit.prevent="saveProject"
        >
            <Field
                v-slot="f"
                :label="editing ? 'Renommer le projet' : 'Nouveau projet'"
                :error="project.errors.name"
            >
                <Input
                    v-bind="f"
                    data-projet-nom
                    v-model="project.name"
                    maxlength="80"
                    required
                />
            </Field>
            <Field
                v-slot="f"
                label="Client"
                optional
                :error="project.errors.client"
            >
                <Input v-bind="f" v-model="project.client" maxlength="120" />
            </Field>
            <div class="flex justify-end gap-2 sm:col-span-2">
                <Button
                    v-if="editing"
                    type="button"
                    variant="ghost"
                    @click="
                        editing = null;
                        project.reset();
                    "
                    >Annuler</Button
                >
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="project.processing"
                    >{{
                        editing ? 'Enregistrer le projet' : 'Créer le projet'
                    }}</Button
                >
            </div>
        </form>
    </Panel>

    <Panel
        title="Sondes externes"
        text="Une seconde machine peut mesurer tes sites depuis un autre réseau. Elle reçoit un jeton limité à la lecture des cibles et à l’envoi des mesures."
    >
        <Row
            v-for="p in props.probes"
            :key="p.id"
            :title="p.name"
            :text="`Vue ${ago(p.last_seen_at)}`"
        >
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Révoquer ${p.name}`"
                @click="remove('probe', p.id, p.name)"
                ><Trash2
            /></Button>
        </Row>
        <form
            class="flex flex-wrap items-end gap-3"
            :class="{ 'mt-5 border-t pt-5': props.probes.length }"
            @submit.prevent="addProbe"
        >
            <Field
                v-slot="f"
                label="Nom de la sonde"
                class="min-w-52 flex-1"
                :error="probe.errors.name"
            >
                <Input
                    v-bind="f"
                    v-model="probe.name"
                    maxlength="40"
                    required
                />
            </Field>
            <Button type="submit" variant="outline" :disabled="probe.processing"
                >Créer un jeton</Button
            >
        </form>
    </Panel>

    <Panel
        title="Membres"
        text="Les comptes se créent depuis le serveur, jamais par une inscription publique."
    >
        <Row
            v-for="m in props.members"
            :key="m.id"
            :title="m.name"
            :text="m.email"
        >
            <StatusTag
                :label="m.role === 'owner' ? 'Propriétaire' : 'Membre'"
                :tone="m.role === 'owner' ? 'ok' : 'off'"
            />
        </Row>
    </Panel>
</template>
