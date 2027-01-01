<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import Field from '@/components/Field.vue';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/password/confirm';

defineOptions({
    layout: {
        title: 'Confirme ton identité',
        description:
            'Cette page est protégée. La confirmation vaut 15 minutes.',
    },
});
</script>

<template>
    <Head title="Confirmation" />
    <Form
        v-slot="{ errors, processing }"
        v-bind="store.form()"
        reset-on-error
        class="grid gap-4"
    >
        <Field v-slot="f" label="Mot de passe" :error="errors.password">
            <PasswordInput
                v-bind="f"
                v-focus
                name="password"
                required
                autocomplete="current-password"
                enterkeyhint="go"
            />
        </Field>
        <Button type="submit" class="w-full" :disabled="processing">
            <Spinner v-if="processing" />Confirmer
        </Button>
    </Form>
    <PasskeyVerify
        label="Utiliser une clé d’accès"
        :routes="{ options: confirmOptions(), submit: confirmStore() }"
    />
</template>
