<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { usePasskeyRegister } from '@laravel/passkeys/vue';
import { KeyRound, Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import Field from '@/components/Field.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { confirm, secure } from '@/composables/useDialogs';
import type { Passkey } from '@/types';

defineProps<{ passkeys: Passkey[] }>();

const name = ref('');
const adding = ref(false);
const { register, isLoading, error, isSupported } = usePasskeyRegister({
    onSuccess: () => {
        name.value = '';
        adding.value = false;
        router.reload();
    },
});

async function remove(p: Passkey) {
    if (
        await confirm({
            title: `Retirer la clé « ${p.name} » ?`,
            text: 'Tu ne pourras plus te connecter avec cette clé d’accès.',
            action: 'Retirer la clé',
            destructive: true,
        })
    ) {
        await secure(() =>
            router.delete(destroy.url(p.id), { preserveScroll: true }),
        );
    }
}
</script>

<template>
    <Panel
        title="Clés d’accès"
        text="Connexion par empreinte, visage ou clé de sécurité. Sans application d’authentification, le mot de passe seul ne permet plus de se connecter."
    >
        <template #actions>
            <Button
                v-if="isSupported && !adding"
                variant="outline"
                @click="adding = true"
                ><Plus />Ajouter une clé</Button
            >
        </template>
        <Row
            v-for="p in passkeys"
            :key="p.id"
            :title="p.name"
            :text="`Ajoutée ${p.created_at_diff}${p.last_used_at_diff ? `, utilisée ${p.last_used_at_diff}` : ', jamais utilisée'}`"
        >
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Retirer la clé ${p.name}`"
                @click="remove(p)"
                ><Trash2
            /></Button>
        </Row>
        <p
            v-if="!passkeys.length && !adding"
            class="flex items-center gap-2.5 text-[13px] text-muted-foreground"
        >
            <KeyRound class="size-4" />{{
                isSupported
                    ? 'Aucune clé enregistrée.'
                    : 'Ce navigateur ne gère pas les clés d’accès.'
            }}
        </p>
        <form
            v-if="adding"
            class="mt-4 grid gap-4 border-t pt-4"
            @submit.prevent="register(name)"
        >
            <Field
                v-slot="f"
                label="Nom de la clé"
                hint="Pour la reconnaître plus tard, par exemple « MacBook »."
                :error="error ?? undefined"
            >
                <Input
                    v-bind="f"
                    v-model="name"
                    v-focus
                    maxlength="60"
                    required
                />
            </Field>
            <div class="flex justify-end gap-2">
                <Button type="button" variant="outline" @click="adding = false"
                    >Annuler</Button
                >
                <Button type="submit" :disabled="isLoading"
                    >Enregistrer la clé</Button
                >
            </div>
        </form>
    </Panel>
</template>
