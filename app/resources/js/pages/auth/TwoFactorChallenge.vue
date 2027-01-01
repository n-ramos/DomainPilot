<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import Field from '@/components/Field.vue';
import InputError from '@/components/InputError.vue';
import OtpInput from '@/components/OtpInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { store } from '@/routes/two-factor/login';

defineOptions({
    layout: {
        title: 'Second facteur',
        description:
            'Saisis le code de ton application d’authentification, ou un code de secours.',
    },
});
const recovery = ref(false);
const code = ref('');
</script>

<template>
    <Head title="Second facteur" />
    <Form
        :key="String(recovery)"
        v-slot="{ errors, processing }"
        v-bind="store.form()"
        class="grid gap-5"
        @error="code = ''"
    >
        <div v-if="!recovery" class="flex flex-col items-center gap-3">
            <input type="hidden" name="code" :value="code" />
            <OtpInput
                v-model="code"
                :disabled="processing"
                :aria-invalid="errors.code ? true : undefined"
                :aria-describedby="errors.code ? 'code-erreur' : undefined"
            />
            <InputError id="code-erreur" :message="errors.code" />
        </div>
        <Field
            v-else
            v-slot="f"
            label="Code de secours"
            :error="errors.recovery_code"
        >
            <Input
                v-bind="f"
                v-focus
                name="recovery_code"
                autocomplete="off"
                autocapitalize="off"
                class="font-mono"
                required
            />
        </Field>
        <Button type="submit" class="w-full" :disabled="processing"
            >Continuer</Button
        >
        <Button
            type="button"
            variant="link"
            @click="
                recovery = !recovery;
                code = '';
            "
            >{{
                recovery
                    ? 'Utiliser l’application d’authentification'
                    : 'Utiliser un code de secours'
            }}</Button
        >
    </Form>
</template>
