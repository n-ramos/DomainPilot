<script setup lang="ts">
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { KeyRound } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    index as passkeyOptions,
    store as passkeyConfirm,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import CopyButton from '@/components/CopyButton.vue';
import Field from '@/components/Field.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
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
import {
    answerConfirm,
    answerIdentity,
    confirmRequest,
    identityOpen,
} from '@/composables/useDialogs';
import { onceSecret } from '@/lib/flash';
import { errorMessage, json } from '@/lib/http';
import { store as confirmPassword } from '@/routes/password/confirm';

const typed = ref('');
const canConfirm = computed(
    () =>
        !confirmRequest.value?.typed ||
        typed.value.trim().toLowerCase() ===
            confirmRequest.value.typed.toLowerCase(),
);
watch(confirmRequest, () => (typed.value = ''));

const password = ref('');
const error = ref('');
const busy = ref(false);
watch(identityOpen, () => {
    password.value = '';
    error.value = '';
});

async function submitPassword() {
    if (busy.value) {
        return;
    }

    busy.value = true;
    error.value = '';

    try {
        await json(confirmPassword(), { password: password.value });
        answerIdentity(true);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

const passkey = usePasskeyVerify({
    routes: { options: passkeyOptions().url, submit: passkeyConfirm().url },
    onSuccess: () => answerIdentity(true),
});
</script>

<template>
    <!-- v-if : une fenêtre créée à l'ouverture passe devant celle de la page, quel que soit l'ordre de montage. -->
    <Dialog
        v-if="confirmRequest"
        open
        @update:open="(open) => !open && answerConfirm(false)"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="pr-8 leading-snug">{{
                    confirmRequest.title
                }}</DialogTitle>
                <DialogDescription class="leading-relaxed">{{
                    confirmRequest.text
                }}</DialogDescription>
            </DialogHeader>
            <form
                class="grid gap-5"
                @submit.prevent="canConfirm && answerConfirm(true)"
            >
                <Field
                    v-if="confirmRequest.typed"
                    v-slot="f"
                    :label="`Saisis « ${confirmRequest.typed} » pour confirmer`"
                >
                    <Input
                        v-bind="f"
                        v-model="typed"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                    />
                </Field>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="answerConfirm(false)"
                        >Annuler</Button
                    >
                    <Button
                        type="submit"
                        :variant="
                            confirmRequest.destructive
                                ? 'destructive'
                                : 'default'
                        "
                        :disabled="!canConfirm"
                        >{{ confirmRequest.action }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        v-if="identityOpen"
        open
        @update:open="(open) => !open && answerIdentity(false)"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Confirme ton identité</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >Cette action est sensible. La confirmation vaut quinze
                    minutes et ta saisie est conservée.</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-5" @submit.prevent="submitPassword">
                <Field v-slot="f" label="Mot de passe" :error="error">
                    <PasswordInput
                        v-bind="f"
                        v-model="password"
                        autocomplete="current-password"
                        enterkeyhint="go"
                        required
                    />
                </Field>
                <InputError :message="passkey.error.value ?? undefined" />
                <DialogFooter>
                    <Button
                        v-if="passkey.isSupported.value"
                        type="button"
                        variant="outline"
                        :disabled="passkey.isLoading.value"
                        @click="passkey.verify()"
                        ><KeyRound />Clé d’accès</Button
                    >
                    <Button type="submit" :disabled="busy"
                        ><Spinner v-if="busy" />Confirmer</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        v-if="onceSecret"
        open
        @update:open="(open) => !open && (onceSecret = null)"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ onceSecret.title }}</DialogTitle>
                <DialogDescription class="leading-relaxed">{{
                    onceSecret.hint
                }}</DialogDescription>
            </DialogHeader>
            <code
                class="rounded-md bg-muted p-3.5 font-mono text-xs break-all select-all"
                >{{ onceSecret.value }}</code
            >
            <DialogFooter>
                <CopyButton :value="onceSecret.value" label="Copier" />
                <Button size="sm" @click="onceSecret = null"
                    >J’ai noté la valeur</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
