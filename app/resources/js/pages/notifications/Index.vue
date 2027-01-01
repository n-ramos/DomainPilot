<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Bell, CheckCheck, Trash2 } from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';
import NotificationList from '@/components/notifications/NotificationList.vue';
import PushStatus from '@/components/notifications/PushStatus.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import Segmented from '@/components/Segmented.vue';
import { Button } from '@/components/ui/button';
import { confirm } from '@/composables/useDialogs';
import { useNotifications } from '@/composables/useNotifications';
import { ago, plural } from '@/lib/format';
import { notifyError } from '@/lib/flash';
import { errorMessage } from '@/lib/http';
import { forget, index } from '@/routes/notifications';
import { edit as profile } from '@/routes/profile';
import { edit } from '@/routes/workspace';
import type { NotificationRow } from '@/types';

type Device = {
    id: number;
    device: string;
    last_sent_at: string | null;
    last_error: string | null;
    created_at: string;
};
defineProps<{
    notifications: {
        data: NotificationRow[];
        page: number;
        pages: number;
        total: number;
    };
    filter: '' | 'non-lues';
    devices: Device[];
    mail: string | null;
    delay: number;
}>();
const { unread, readAll } = useNotifications();

const show = (filtre?: string) =>
    router.get(index().url, filtre ? { filtre } : {}, {
        preserveScroll: true,
        preserveState: true,
    });

async function markAll() {
    try {
        await readAll();
        router.reload();
    } catch (e) {
        notifyError(errorMessage(e));
    }
}

async function remove(d: Device) {
    if (
        await confirm({
            title: `Retirer « ${d.device} » ?`,
            text: 'Cet appareil ne recevra plus de notifications. Tu pourras le réactiver depuis la cloche.',
            action: 'Retirer',
            destructive: true,
        })
    ) {
        router.delete(forget(d.id).url, { preserveScroll: true });
    }
}
</script>

<template>
    <PageHeader
        title="Notifications"
        text="Incidents, rétablissements et opérations qui t’attendent. Conservées 90 jours."
    >
        <Button v-if="unread" variant="outline" @click="markAll"
            ><CheckCheck />Tout marquer lu</Button
        >
    </PageHeader>
    <Panel title="Cet appareil"><PushStatus /></Panel>
    <Panel title="Relance par email"
        ><template #actions
            ><Button as-child variant="outline" size="sm"
                ><Link :href="profile().url + '#notifications'"
                    >Régler</Link
                ></Button
            ></template
        >
        <p
            v-if="mail"
            class="text-[13px] leading-relaxed text-muted-foreground"
        >
            Ce qui n’est pas lu au bout de {{ delay }} minutes part, selon tes
            réglages, à
            <b class="font-medium [overflow-wrap:anywhere] text-foreground">{{
                mail
            }}</b>, en un seul message.
        </p>
        <Notice v-else tone="warn"
            >Aucun email ne part : active les alertes par email dans
            <Link
                :href="edit().url"
                class="font-medium underline underline-offset-2"
                >les paramètres de l’espace</Link
            >.</Notice
        >
    </Panel>
    <Panel :title="plural(notifications.total, 'notification')" flush>
        <template #actions>
            <Segmented
                :model-value="filter"
                label="Afficher"
                :options="[
                    { value: '', label: 'Toutes' },
                    { value: 'non-lues', label: 'Non lues' },
                ]"
                @update:model-value="show"
            />
        </template>
        <EmptyState
            v-if="!notifications.data.length"
            :icon="Bell"
            :title="filter ? 'Tout est lu' : 'Rien à signaler'"
            :text="
                filter
                    ? 'Aucune notification ne t’attend.'
                    : 'Les incidents, les rétablissements et les opérations qui t’attendent arrivent ici.'
            "
            class="border-t"
        />
        <NotificationList v-else :items="notifications.data" class="border-t" />
        <Pagination :page="notifications.page" :pages="notifications.pages" />
    </Panel>
    <Panel
        v-if="devices.length"
        title="Appareils"
        text="Chaque appareil activé reçoit tes notifications."
    >
        <Row
            v-for="d in devices"
            :key="d.id"
            :title="d.device"
            :text="`Dernier envoi ${ago(d.last_sent_at)}`"
        >
            <template v-if="d.last_error" #detail>
                <p class="mt-1 text-xs text-danger">{{ d.last_error }}</p>
            </template>
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Retirer ${d.device}`"
                @click="remove(d)"
                ><Trash2
            /></Button>
        </Row>
    </Panel>
</template>
