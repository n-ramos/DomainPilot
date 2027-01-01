<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleCheck } from '@lucide/vue';
import Row from '@/components/Row.vue';
import StatusTag from '@/components/StatusTag.vue';
import { domainTab } from '@/lib/domain';
import { dateTime, duration } from '@/lib/format';
import type { Incident } from '@/types';

defineProps<{ incidents: Incident[] }>();
</script>

<template>
    <Row
        v-for="i in incidents"
        :key="i.id"
        :title="i.message"
        :text="`${dateTime(i.started_at)}, ${i.resolved_at ? 'durée' : 'depuis'} ${duration(i.started_at, i.resolved_at)}`"
    >
        <Link
            v-if="i.domain && i.domain_id"
            :href="domainTab(i.domain_id, 'monitoring')"
            class="text-[13px] font-medium underline-offset-4 hover:underline"
            >{{ i.domain }}</Link
        >
        <StatusTag
            :label="i.resolved_at ? 'Rétabli' : 'En cours'"
            :tone="i.resolved_at ? 'ok' : i.kind === 'down' ? 'danger' : 'warn'"
        />
    </Row>
    <p
        v-if="!incidents.length"
        class="flex items-center gap-2.5 text-[13px] text-muted-foreground"
    >
        <CircleCheck class="size-4.5 text-brand" />Aucun incident enregistré.
    </p>
</template>
