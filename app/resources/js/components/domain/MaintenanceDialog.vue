<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import Field from '@/components/Field.vue';
import SelectBox from '@/components/SelectBox.vue';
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
import { store } from '@/routes/maintenance';
import type { Ref } from '@/types';

const props = defineProps<{ domains: Ref[] }>();
const open = defineModel<boolean>('open', { required: true });
const form = useForm({
    domain: null as number | null,
    starts_at: '',
    ends_at: '',
    reason: '',
});

/** Valeur attendue par un champ datetime-local, dans le fuseau du navigateur. */
const local = (d: Date) =>
    new Date(d.getTime() - d.getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 16);

watch(open, (on) => {
    if (on) {
        form.clearErrors();
        form.domain = props.domains[0]?.id ?? null;
        form.starts_at = local(new Date());
        form.ends_at = local(new Date(Date.now() + 3600_000));
        form.reason = '';
    }
});

const save = () =>
    form.domain &&
    form
        .transform((d) => ({
            starts_at: new Date(d.starts_at).toISOString(),
            ends_at: new Date(d.ends_at).toISOString(),
            reason: d.reason,
        }))
        .submit(store(form.domain), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Planifier une maintenance</DialogTitle>
                <DialogDescription class="leading-relaxed"
                    >Les contrôles continuent, sans alerte ni effet sur la
                    disponibilité.</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="save">
                <Field v-if="domains.length > 1" v-slot="f" label="Domaine">
                    <SelectBox
                        v-bind="f"
                        v-model="form.domain"
                        :options="
                            domains.map((d) => ({ value: d.id, label: d.name }))
                        "
                    />
                </Field>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Field
                        v-slot="f"
                        label="Début"
                        :error="form.errors.starts_at"
                    >
                        <Input
                            v-bind="f"
                            v-model="form.starts_at"
                            type="datetime-local"
                            required
                        />
                    </Field>
                    <Field v-slot="f" label="Fin" :error="form.errors.ends_at">
                        <Input
                            v-bind="f"
                            v-model="form.ends_at"
                            type="datetime-local"
                            required
                        />
                    </Field>
                </div>
                <Field
                    v-slot="f"
                    label="Motif"
                    optional
                    :error="form.errors.reason"
                >
                    <Input v-bind="f" v-model="form.reason" maxlength="200" />
                </Field>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="form.processing"
                        >Planifier</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
