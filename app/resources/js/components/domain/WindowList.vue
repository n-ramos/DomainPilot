<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import Row from '@/components/Row.vue';
import { Button } from '@/components/ui/button';
import { dateTime, parse } from '@/lib/format';
import { destroy } from '@/routes/maintenance';
import type { MaintenanceWindow } from '@/types';

const props = defineProps<{
    windows: MaintenanceWindow[];
    domainId?: number;
    editable: boolean;
}>();
const running = (w: MaintenanceWindow) =>
    parse(w.starts_at).getTime() <= Date.now();
const end = (w: MaintenanceWindow) =>
    router.delete(
        destroy({ domain: w.domain_id ?? props.domainId ?? 0, window: w.id })
            .url,
        { preserveScroll: true },
    );
</script>

<template>
    <Row
        v-for="w in windows"
        :key="w.id"
        :title="w.reason || 'Maintenance'"
        :text="`${w.domain ? `${w.domain}, ` : ''}du ${dateTime(w.starts_at)} au ${dateTime(w.ends_at)}`"
    >
        <Button v-if="editable" variant="outline" size="sm" @click="end(w)">{{
            running(w) ? 'Terminer' : 'Annuler'
        }}</Button>
    </Row>
</template>
