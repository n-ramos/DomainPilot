<script setup lang="ts">
import { Form, router } from '@inertiajs/vue3';
import { onUnmounted, ref } from 'vue';
import AlertError from '@/components/AlertError.vue';
import CopyButton from '@/components/CopyButton.vue';
import InputError from '@/components/InputError.vue';
import OtpInput from '@/components/OtpInput.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { confirm as ask, secure } from '@/composables/useDialogs';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import {
    confirm,
    disable,
    enable,
    regenerateRecoveryCodes,
} from '@/routes/two-factor';

defineProps<{ enabled: boolean }>();

const {
    qrCodeSvg,
    manualSetupKey,
    recoveryCodesList,
    errors,
    fetchSetupData,
    fetchRecoveryCodes,
    clearTwoFactorAuthData,
} = useTwoFactorAuth();
const setup = ref(false);
const shown = ref(false);
const code = ref('');
onUnmounted(clearTwoFactorAuthData);

const start = () =>
    secure(() =>
        router.post(
            enable().url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setup.value = true;
                    void fetchSetupData();
                },
            },
        ),
    );

async function showCodes() {
    if (shown.value) {
        shown.value = false;

        return;
    }

    await secure(async () => {
        await fetchRecoveryCodes();
        shown.value = true;
    });
}

async function stop() {
    if (
        await ask({
            title: 'Désactiver le second facteur ?',
            text: 'Un mot de passe volé suffirait alors pour ouvrir ton espace.',
            action: 'Désactiver',
            destructive: true,
        })
    ) {
        await secure(() =>
            router.delete(disable().url, { preserveScroll: true }),
        );
    }
}

async function regenerate() {
    if (
        await ask({
            title: 'Régénérer les codes de secours ?',
            text: 'Les codes déjà rangés cesseront de fonctionner. Il faudra garder les nouveaux.',
            action: 'Régénérer',
            destructive: true,
        })
    ) {
        await secure(() =>
            router.post(
                regenerateRecoveryCodes().url,
                {},
                { preserveScroll: true, onSuccess: () => fetchRecoveryCodes() },
            ),
        );
    }
}
</script>

<template>
    <Panel
        title="Application d’authentification"
        text="Un code à six chiffres est demandé après le mot de passe."
    >
        <template #actions>
            <StatusTag :value="enabled ? 'active' : 'disabled'" />
        </template>
        <div class="flex flex-wrap gap-2">
            <Button v-if="!enabled" data-test="activer-2fa" @click="start"
                >Activer</Button
            >
            <template v-else>
                <Button variant="outline" @click="showCodes">{{
                    shown ? 'Masquer les codes' : 'Codes de secours'
                }}</Button>
                <Button variant="ghost" class="text-danger" @click="stop"
                    >Désactiver</Button
                >
            </template>
        </div>
        <div v-if="shown && enabled" class="mt-4 grid gap-3">
            <AlertError v-if="errors.length" :errors="errors" />
            <pre
                v-else
                class="grid grid-cols-1 gap-1 rounded-md bg-muted p-4 font-mono text-xs sm:grid-cols-2"
            ><span v-for="c in recoveryCodesList" :key="c">{{ c }}</span></pre>
            <div class="flex flex-wrap gap-2">
                <CopyButton
                    :value="recoveryCodesList.join('\n')"
                    label="Copier"
                />
                <Button variant="outline" size="sm" @click="regenerate"
                    >Régénérer</Button
                >
            </div>
            <p class="text-xs text-muted-foreground">
                Chaque code sert une seule fois si tu perds ton téléphone.
                Garde-les dans ton gestionnaire de mots de passe.
            </p>
        </div>

        <Dialog v-model:open="setup">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Relier ton application</DialogTitle>
                    <DialogDescription class="leading-relaxed"
                        >Scanne ce code, puis saisis les six chiffres
                        affichés.</DialogDescription
                    >
                </DialogHeader>
                <AlertError v-if="errors.length" :errors="errors" />
                <template v-else>
                    <!-- eslint-disable vue/no-v-html : SVG généré par notre serveur -->
                    <div
                        v-if="qrCodeSvg"
                        class="mx-auto w-52 rounded-lg bg-white p-3 [&>svg]:size-full"
                        v-html="qrCodeSvg"
                    />
                    <div
                        v-else
                        class="mx-auto grid size-52 place-items-center rounded-lg bg-muted"
                    >
                        <Spinner />
                    </div>
                    <div
                        v-if="manualSetupKey"
                        class="flex items-center gap-2 rounded-md bg-muted p-2 pl-3.5"
                    >
                        <code
                            class="min-w-0 flex-1 font-mono text-xs break-all"
                            data-test="cle-2fa"
                            >{{ manualSetupKey }}</code
                        >
                        <CopyButton :value="manualSetupKey" name="la clé" />
                    </div>
                </template>
                <Form
                    v-slot="{ errors: formErrors, processing }"
                    v-bind="confirm.form()"
                    error-bag="confirmTwoFactorAuthentication"
                    class="grid gap-4"
                    @error="code = ''"
                    @success="
                        setup = false;
                        shown = true;
                        fetchRecoveryCodes();
                    "
                >
                    <input type="hidden" name="code" :value="code" />
                    <div class="flex flex-col items-center gap-2">
                        <OtpInput
                            v-model="code"
                            :disabled="processing"
                            :aria-invalid="formErrors.code ? true : undefined"
                            :aria-describedby="
                                formErrors.code ? 'code-erreur' : undefined
                            "
                        />
                        <InputError
                            id="code-erreur"
                            :message="formErrors.code"
                        />
                    </div>
                    <Button
                        type="submit"
                        class="w-full"
                        :disabled="processing || code.length < 6"
                        >Vérifier et activer</Button
                    >
                </Form>
            </DialogContent>
        </Dialog>
    </Panel>
</template>
