<script setup lang="ts">
import { BellOff, BellRing, Check, Share } from '@lucide/vue';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useNotifications } from '@/composables/useNotifications';
import { notifyError } from '@/lib/flash';
import { errorMessage, json } from '@/lib/http';
import { test } from '@/routes/notifications';

const { push, enable, disable, refresh } = useNotifications();
const busy = ref(false);

async function run(action: () => Promise<unknown>, done?: string) {
    busy.value = true;

    try {
        await action();

        if (done) {
            toast.success(done);
        }
    } catch (e) {
        notifyError(errorMessage(e));
    } finally {
        busy.value = false;
    }
}

const activate = () => run(enable);
const deactivate = () =>
    run(disable, 'Notifications coupées sur cet appareil.');
const send = () =>
    run(async () => {
        await json(test());
        await refresh();
    }, 'Test envoyé. Il arrive en quelques secondes.');
</script>

<template>
    <div
        v-if="push !== 'loading'"
        class="flex flex-wrap items-center gap-x-3 gap-y-2 text-[13px] text-muted-foreground"
    >
        <template v-if="push === 'off'">
            <BellRing class="size-4 shrink-0" aria-hidden="true" />
            <p class="min-w-0 flex-1 basis-40">
                Reçois tes alertes sur cet appareil, même application fermée.
            </p>
            <Button size="sm" :disabled="busy" @click="activate"
                ><Spinner v-if="busy" />Activer</Button
            >
        </template>
        <template v-else-if="push === 'on'">
            <Check class="size-4 shrink-0 text-brand" aria-hidden="true" />
            <p class="min-w-0 flex-1 basis-40">
                Notifications actives sur cet appareil.
            </p>
            <span class="flex gap-1">
                <Button
                    variant="ghost"
                    size="sm"
                    :disabled="busy"
                    @click="deactivate"
                    >Couper</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="busy"
                    @click="send"
                    ><Spinner v-if="busy" />Tester</Button
                >
            </span>
        </template>
        <template v-else>
            <Share
                v-if="push === 'install'"
                class="size-4 shrink-0"
                aria-hidden="true"
            />
            <BellOff v-else class="size-4 shrink-0" aria-hidden="true" />
            <p class="min-w-0 flex-1 basis-40 leading-relaxed">
                {{
                    push === 'install'
                        ? 'Dans Safari, appuie sur Partager, puis « Sur l’écran d’accueil ». Ouvre ensuite DomainPilot depuis son icône pour activer les notifications.'
                        : push === 'denied'
                          ? 'Notifications bloquées. Autorise DomainPilot dans les réglages de notifications de ton appareil ou du navigateur.'
                          : 'Ce navigateur ne prend pas en charge les notifications.'
                }}
            </p>
        </template>
    </div>
</template>
