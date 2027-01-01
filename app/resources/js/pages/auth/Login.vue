<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import Field from '@/components/Field.vue';
import Notice from '@/components/Notice.vue';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { privacy } from '@/routes';
import { store } from '@/routes/login';

defineOptions({
    layout: {
        title: 'Connexion à DomainPilot',
        description: 'Tes domaines, leurs services et leur état.',
    },
});
defineProps<{ status?: string | null }>();
</script>

<template>
    <Head title="Connexion" />
    <Notice v-if="status" class="mb-4">{{ status }}</Notice>
    <Form
        v-slot="{ errors, processing }"
        v-bind="store.form()"
        :reset-on-error="['password']"
        class="grid gap-4"
    >
        <Field v-slot="f" label="Adresse email" :error="errors.email">
            <Input
                v-bind="f"
                v-focus
                type="email"
                name="email"
                required
                autocomplete="username"
                enterkeyhint="next"
            />
        </Field>
        <Field v-slot="f" label="Mot de passe" :error="errors.password">
            <PasswordInput
                v-bind="f"
                name="password"
                required
                autocomplete="current-password"
                enterkeyhint="go"
            />
        </Field>
        <label class="flex items-center gap-2.5 text-[13px]">
            <Checkbox name="remember" /> Rester connecté sur cet appareil
        </label>
        <Button type="submit" class="mt-1 w-full" :disabled="processing">
            <Spinner v-if="processing" />Se connecter
        </Button>
    </Form>
    <PasskeyVerify label="Utiliser une clé d’accès" />
    <p class="mt-5 text-center text-xs leading-relaxed text-muted-foreground">
        Mot de passe perdu ? Il se réinitialise depuis le serveur, avec la
        commande <code class="font-mono">domainpilot:user password</code>.
    </p>
    <p class="mt-3 text-center text-xs text-muted-foreground">
        <Link :href="privacy()" class="underline underline-offset-4"
            >Confidentialité</Link
        >
    </p>
</template>
