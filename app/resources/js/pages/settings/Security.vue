<script setup lang="ts">
import { Form, Head, router } from '@inertiajs/vue3';
import Field from '@/components/Field.vue';
import ManagePasskeys from '@/components/ManagePasskeys.vue';
import ManageTwoFactor from '@/components/ManageTwoFactor.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import Row from '@/components/Row.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { confirm, secure } from '@/composables/useDialogs';
import { ago } from '@/lib/format';
import { destroy } from '@/routes/sessions';
import { update } from '@/routes/user-password';
import type { Passkey } from '@/types';

defineProps<{
    passkeys: Passkey[];
    twoFactorEnabled: boolean;
    mfaRequired: boolean;
    passwordRules: string;
    sessions: {
        id: string;
        ip: string | null;
        agent: string | null;
        at: string;
        current: boolean;
    }[];
}>();

function device(agent: string | null): string {
    const browser =
        (
            [
                [/Edg/, 'Edge'],
                [/Firefox|FxiOS/, 'Firefox'],
                [/Chrome|CriOS/, 'Chrome'],
                [/Safari/, 'Safari'],
            ] as const
        ).find(([p]) => p.test(agent ?? ''))?.[1] ?? 'Navigateur inconnu';
    const os = (
        [
            [/iPhone|iPad/, 'iOS'],
            [/Android/, 'Android'],
            [/Mac/, 'macOS'],
            [/Windows/, 'Windows'],
            [/Linux/, 'Linux'],
        ] as const
    ).find(([p]) => p.test(agent ?? ''))?.[1];

    return os ? `${browser} sur ${os}` : browser;
}

async function end(id: string) {
    if (
        await confirm({
            title:
                id === 'all'
                    ? 'Fermer toutes les autres sessions ?'
                    : 'Fermer cette session ?',
            text: 'L’appareil devra se reconnecter. « Rester connecté » est aussi annulé sur tous tes appareils.',
            action: 'Fermer',
        })
    ) {
        await secure(() =>
            router.delete(destroy(id).url, { preserveScroll: true }),
        );
    }
}
</script>

<template>
    <Head title="Sécurité du compte" />
    <Notice
        v-if="mfaRequired && !twoFactorEnabled && !passkeys.length"
        tone="warn"
        title="Second facteur obligatoire"
    >
        Active une application d’authentification ou ajoute une clé d’accès pour
        ouvrir le reste de DomainPilot.
    </Notice>

    <ManageTwoFactor :enabled="twoFactorEnabled" />
    <ManagePasskeys :passkeys="passkeys" />

    <Panel title="Mot de passe">
        <Form
            v-slot="{ errors, processing }"
            v-bind="update.form()"
            :options="{ preserveScroll: true }"
            reset-on-success
            :reset-on-error="[
                'password',
                'password_confirmation',
                'current_password',
            ]"
            class="grid gap-4"
        >
            <Field
                v-slot="f"
                label="Mot de passe actuel"
                :error="errors.current_password"
            >
                <PasswordInput
                    v-bind="f"
                    name="current_password"
                    autocomplete="current-password"
                    required
                />
            </Field>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field
                    v-slot="f"
                    label="Nouveau mot de passe"
                    :error="errors.password"
                >
                    <PasswordInput
                        v-bind="f"
                        name="password"
                        autocomplete="new-password"
                        :passwordrules="passwordRules"
                        required
                    />
                </Field>
                <Field
                    v-slot="f"
                    label="Confirmation"
                    :error="errors.password_confirmation"
                >
                    <PasswordInput
                        v-bind="f"
                        name="password_confirmation"
                        autocomplete="new-password"
                        required
                    />
                </Field>
            </div>
            <div class="flex justify-end">
                <Button type="submit" variant="outline" :disabled="processing"
                    >Changer le mot de passe</Button
                >
            </div>
        </Form>
    </Panel>

    <Panel title="Sessions ouvertes">
        <template #actions>
            <Button
                v-if="sessions.length > 1"
                variant="outline"
                size="sm"
                @click="end('all')"
                >Fermer les autres</Button
            >
        </template>
        <Row
            v-for="s in sessions"
            :key="s.id"
            :title="device(s.agent)"
            :text="`${s.ip ?? 'Adresse inconnue'}, active ${ago(s.at)}`"
        >
            <StatusTag v-if="s.current" label="Cet appareil" tone="ok" />
            <Button v-else variant="outline" size="sm" @click="end(s.id)"
                >Fermer</Button
            >
        </Row>
    </Panel>
</template>
