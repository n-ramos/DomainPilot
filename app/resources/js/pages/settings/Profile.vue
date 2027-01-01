<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { secure } from '@/composables/useDialogs';
import { update as savePreferences } from '@/routes/preferences';
import { update } from '@/routes/profile';
import { edit as workspace } from '@/routes/workspace';
import type { NotificationRow } from '@/types';

defineProps<{ mail: boolean; delay: number }>();
const page = usePage();
const user = page.props.auth.user;
const form = useForm({ name: user.name, email: user.email });
const save = () =>
    secure(() => form.submit(update(), { preserveScroll: true }));

type Kind = NotificationRow['kind'];
const KINDS: [Kind, string, string][] = [
    ['alert', 'Pannes', 'Un site ne répond plus.'],
    ['resolved', 'Rétablissements', 'Un site ou un service est revenu.'],
    [
        'warning',
        'Avertissements',
        'Certificat, échéance, DNS ou envoi d’emails.',
    ],
    ['action', 'Validations attendues', 'Une opération attend ton accord.'],
    ['failed', 'Opérations en échec', 'Une étape n’a pas abouti.'],
    ['done', 'Opérations terminées', 'Une opération longue est finie.'],
    ['visual', 'Changements visuels', 'L’aperçu d’un site a nettement changé.'],
    [
        'sync',
        'Domaines ajoutés',
        'La synchronisation a relié de nouveaux domaines.',
    ],
    [
        'update',
        'Mises à jour',
        'Une nouvelle version de DomainPilot est disponible.',
    ],
];
const WAYS = [
    ['push', 'Appareils'],
    ['mail', 'Email'],
] as const;
// Copie locale : deux clics rapprochés ne s'écrasent pas.
const wants = ref(
    Object.fromEntries(
        KINDS.map(([kind]) => [
            kind,
            {
                push: true,
                mail: true,
                ...user.preferences?.notifications?.[kind],
            },
        ]),
    ),
);
function toggle(kind: Kind, way: 'push' | 'mail', on: boolean) {
    const before = wants.value[kind][way];
    wants.value[kind][way] = on;
    router.patch(
        savePreferences().url,
        { notifications: wants.value },
        {
            preserveScroll: true,
            onError: () => (wants.value[kind][way] = before),
        },
    );
}
</script>

<template>
    <Head title="Profil" />
    <Panel title="Profil" text="L’adresse email sert à te connecter.">
        <form class="grid gap-4" @submit.prevent="save">
            <Field v-slot="f" label="Nom" :error="form.errors.name">
                <Input
                    v-bind="f"
                    v-model="form.name"
                    autocomplete="name"
                    required
                />
            </Field>
            <Field v-slot="f" label="Adresse email" :error="form.errors.email">
                <Input
                    v-bind="f"
                    v-model="form.email"
                    type="email"
                    autocomplete="email"
                    required
                />
            </Field>
            <div class="flex justify-end">
                <Button type="submit" :disabled="form.processing"
                    >Enregistrer le profil</Button
                >
            </div>
        </form>
    </Panel>
    <Panel
        id="notifications"
        title="Notifications"
        :text="`Tout reste visible dans la cloche. Choisis ce qui sonne sur tes appareils, et ce qui part par email si tu ne l’as pas lu au bout de ${delay} minutes.`"
    >
        <Notice v-if="!mail" tone="warn" class="mb-5"
            >Aucun email ne part pour l’instant : active les alertes par email
            dans
            <Link
                :href="workspace().url"
                class="font-medium underline underline-offset-2"
                >les paramètres de l’espace</Link
            >.</Notice
        >
        <Row
            v-for="[kind, title, text] in KINDS"
            :key="kind"
            :title="title"
            :text="text"
        >
            <label
                v-for="[way, label] in WAYS"
                :key="way"
                class="flex min-h-9 items-center gap-2 text-[13px]"
                ><Switch
                    :aria-label="`${title}, ${label}`"
                    :model-value="wants[kind][way]"
                    @update:model-value="toggle(kind, way, $event)"
                />{{ label }}</label
            >
        </Row>
    </Panel>
</template>
