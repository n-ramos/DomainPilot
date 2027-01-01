<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { KeyRound } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    label: string;
    routes?: { options: { url: string }; submit: { url: string } };
}>();

const { verify, isLoading, error, isSupported } = usePasskeyVerify({
    ...(props.routes && {
        routes: {
            options: props.routes.options.url,
            submit: props.routes.submit.url,
        },
    }),
    onSuccess: (response) => router.visit(response.redirect ?? '/'),
});
</script>

<template>
    <div v-if="isSupported" class="mt-5 grid gap-3 border-t pt-5">
        <Button
            type="button"
            variant="outline"
            class="w-full"
            :disabled="isLoading"
            @click="verify()"
        >
            <Spinner v-if="isLoading" /><KeyRound v-else />{{ label }}
        </Button>
        <InputError :message="error ?? undefined" />
    </div>
</template>
