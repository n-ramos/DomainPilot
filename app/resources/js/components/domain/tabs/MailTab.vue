<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { Mail, RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import Row from '@/components/Row.vue';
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
import { confirm, secure } from '@/composables/useDialogs';
import { onceSecret } from '@/lib/flash';
import { ago, dateTime } from '@/lib/format';
import { notifyError } from '@/lib/flash';
import { errorMessage, json } from '@/lib/http';
import { refresh, reveal, rotate, test, update } from '@/routes/mail';
import { edit } from '@/routes/wizard';
import type { DomainPage, MailDomainDetail } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();
const ids = (m: MailDomainDetail) => ({ domain: props.domain.id, mail: m.id });
const scroll = { preserveScroll: true };

const testing = ref<MailDomainDetail | null>(null);
const testForm = useForm({ to: '', nonce: '' });

function openTest(m: MailDomainDetail) {
    testing.value = m;
    testForm.clearErrors();
    testForm.nonce = crypto.randomUUID();
}

const sendTest = () =>
    testing.value &&
    testForm.submit(test(ids(testing.value)), {
        ...scroll,
        onSuccess: () => (testing.value = null),
    });

const editing = ref<MailDomainDetail | null>(null);
const form = useForm({ from_address: '', from_name: '', key: '' });

function openEdit(m: MailDomainDetail) {
    editing.value = m;
    form.clearErrors();
    form.from_address = m.from_address ?? `noreply@${m.fqdn}`;
    form.from_name = m.from_name ?? '';
    form.key = '';
}

const save = () => {
    const m = editing.value;

    if (m) {
        void secure(() =>
            form.submit(update(ids(m)), {
                ...scroll,
                onSuccess: () => (editing.value = null),
            }),
        );
    }
};

const show = (m: MailDomainDetail) =>
    secure(async () => {
        try {
            const { secret } = await json<{ secret: string }>(reveal(ids(m)));
            onceSecret.value = {
                title: 'Clé d’envoi Resend',
                hint: `Limitée à l’envoi depuis ${m.fqdn}. L’affichage est noté dans le journal.`,
                value: secret,
            };
        } catch (e) {
            notifyError(errorMessage(e));
        }
    });

async function renew(m: MailDomainDetail) {
    if (
        await confirm({
            title: m.has_key
                ? 'Créer une nouvelle clé d’envoi ?'
                : 'Créer une clé d’envoi ?',
            text: m.has_key
                ? 'L’ancienne clé reste valide jusqu’à ce que tu la révoques chez Resend. Mets d’abord à jour ton application.'
                : `Limitée à ${m.fqdn} et gardée chiffrée ici. Les clés déjà utilisées par tes applications ne changent pas.`,
            action: 'Créer la clé',
        })
    ) {
        await secure(() => router.post(rotate(ids(m)).url));
    }
}

const example = computed(() => {
    const m = props.mail?.domains[0];

    return m
        ? `MAIL_MAILER=resend\nMAIL_FROM_ADDRESS=${m.from_address ?? `noreply@${m.fqdn}`}\nRESEND_API_KEY=re_…`
        : '';
});
</script>

<template>
    <template v-if="mail">
        <Panel v-if="!mail.domains.length">
            <EmptyState
                :icon="Mail"
                title="Aucun envoi depuis ce domaine"
                text="Resend peut envoyer les emails de ton application depuis cette adresse. Ta réception actuelle n’est pas modifiée."
            >
                <Button v-if="can.own" as-child variant="outline"
                    ><Link :href="edit(domain.id)"
                        >Activer l’envoi</Link
                    ></Button
                >
            </EmptyState>
        </Panel>

        <Panel
            v-for="m in mail.domains"
            :key="m.id"
            :title="m.fqdn"
            :text="`Expéditeur : ${m.from_name ? `${m.from_name}, ` : ''}${m.from_address ?? 'non choisi'}`"
        >
            <template #actions>
                <StatusTag :value="m.status" />
                <Button
                    v-if="can.edit"
                    variant="outline"
                    size="sm"
                    @click="router.post(refresh(ids(m)).url, {}, scroll)"
                    ><RefreshCw />Relire</Button
                >
            </template>
            <Notice v-if="m.last_error" tone="danger" class="mb-4">{{
                m.last_error
            }}</Notice>
            <Notice
                v-else-if="m.status.endsWith('failed')"
                tone="danger"
                class="mb-4"
                >Resend n’a pas trouvé toutes les entrées DNS attendues. Compare
                celles-ci à ta zone, corrige, puis relance la vérification
                depuis Resend.</Notice
            >
            <Notice
                v-else-if="m.status !== 'verified'"
                tone="info"
                class="mb-4"
            >
                Resend vérifie les entrées DNS, ce qui prend de quelques minutes
                à 72 heures.<template v-if="m.next_check_at">
                    Prochaine lecture {{ ago(m.next_check_at) }}.</template
                >
            </Notice>
            <Row
                v-for="r in m.records ?? []"
                :key="r.type + r.name + r.value"
                :title="`${r.record ?? r.type} · ${r.type} ${r.name}`"
            >
                <template #detail>
                    <p
                        class="mt-1 line-clamp-2 font-mono text-xs break-all text-muted-foreground"
                        :title="r.value"
                    >
                        {{
                            r.priority !== undefined && r.priority !== null
                                ? `${r.priority} `
                                : ''
                        }}{{ r.value }}
                    </p>
                </template>
                <StatusTag :value="r.status ?? 'unknown'" />
                <CopyButton :value="r.value" :name="`la valeur ${r.type}`" />
            </Row>
            <Row
                title="DMARC"
                :text="
                    mail.dmarc?.message ??
                    'Contrôlé séparément : Resend ne le demande pas pour vérifier le domaine.'
                "
            >
                <StatusTag
                    :value="mail.dmarc?.state ?? 'unknown'"
                    :label="
                        mail.dmarc?.state === 'active' ? 'Présent' : undefined
                    "
                />
            </Row>
            <div v-if="can.own" class="mt-5 flex flex-wrap gap-2 border-t pt-5">
                <Button
                    :disabled="m.status !== 'verified' || !m.has_key"
                    :title="
                        m.status !== 'verified'
                            ? 'Disponible une fois le domaine vérifié'
                            : !m.has_key
                              ? 'Une clé d’envoi est nécessaire'
                              : undefined
                    "
                    @click="openTest(m)"
                    >Envoyer un test</Button
                >
                <Button variant="outline" @click="openEdit(m)"
                    >Expéditeur et clé</Button
                >
                <Button v-if="m.has_key" variant="outline" @click="show(m)"
                    >Afficher la clé</Button
                >
                <Button variant="ghost" @click="renew(m)">{{
                    m.has_key ? 'Renouveler la clé' : 'Créer une clé d’envoi'
                }}</Button>
            </div>
            <p
                v-if="can.own && (m.status !== 'verified' || !m.has_key)"
                class="mt-2 text-xs text-muted-foreground"
            >
                L’envoi de test demande un domaine vérifié et une clé d’envoi
                dédiée.
            </p>
        </Panel>

        <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
            <Panel
                title="Réception"
                text="Lue dans ta zone et jamais modifiée par la mise en place de Resend."
            >
                <Row
                    v-for="r in mail.reception"
                    :key="r.content"
                    :title="r.content"
                    :text="`MX ${r.name}, priorité ${r.priority ?? 0}`"
                />
                <p
                    v-if="!mail.reception.length"
                    class="text-[13px] text-muted-foreground"
                >
                    Aucune entrée MX connue : ce domaine ne reçoit pas d’emails.
                </p>
            </Panel>
            <Panel v-if="example" title="Exemple Laravel">
                <template #actions
                    ><CopyButton :value="example" label="Copier"
                /></template>
                <pre
                    class="overflow-x-auto rounded-md bg-muted p-3.5 font-mono text-xs leading-relaxed"
                    >{{ example }}</pre>
                <p class="mt-3 text-xs leading-relaxed text-muted-foreground">
                    Utilise la clé d’envoi de ce domaine. La clé
                    d’administration Resend ne quitte jamais DomainPilot.
                </p>
            </Panel>
        </div>

        <Panel v-if="mail.messages.length" title="Derniers envois">
            <Row
                v-for="msg in mail.messages"
                :key="msg.id"
                :title="msg.recipient"
                :text="`${msg.kind === 'test' ? 'Test' : 'Alerte'}, ${dateTime(msg.created_at)}${msg.error ? `. ${msg.error}` : ''}`"
            >
                <StatusTag :value="msg.status" />
            </Row>
        </Panel>
    </template>

    <Dialog
        :open="testing !== null"
        @update:open="(o) => !o && (testing = null)"
    >
        <DialogContent v-if="testing" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Envoyer un email de test</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >Un vrai message part de
                    {{ testing.from_address ?? testing.fqdn }} et compte dans
                    ton quota Resend.</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-5" @submit.prevent="sendTest">
                <Field
                    v-slot="f"
                    label="Destinataire"
                    :error="testForm.errors.to"
                >
                    <Input
                        v-bind="f"
                        v-model="testForm.to"
                        type="email"
                        autocomplete="email"
                        enterkeyhint="send"
                        required
                    />
                </Field>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="testing = null"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="testForm.processing"
                        >Envoyer le test</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="editing !== null"
        @update:open="(o) => !o && (editing = null)"
    >
        <DialogContent v-if="editing" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Expéditeur et clé</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >La clé est chiffrée sur le serveur et ne sert qu’à
                    {{ editing.fqdn }}.</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="save">
                <Field
                    v-slot="f"
                    label="Adresse d’expédition"
                    :error="form.errors.from_address"
                >
                    <Input
                        v-bind="f"
                        v-model="form.from_address"
                        type="email"
                        required
                    />
                </Field>
                <Field
                    v-slot="f"
                    label="Nom affiché"
                    optional
                    :error="form.errors.from_name"
                >
                    <Input v-bind="f" v-model="form.from_name" maxlength="80" />
                </Field>
                <Field
                    v-slot="f"
                    label="Clé d’envoi existante"
                    optional
                    hint="Laisse vide pour garder la clé actuelle."
                    :error="form.errors.key"
                >
                    <PasswordInput
                        v-bind="f"
                        v-model="form.key"
                        autocomplete="off"
                        placeholder="re_"
                    />
                </Field>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="editing = null"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="form.processing"
                        >Enregistrer</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
