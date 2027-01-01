<script setup lang="ts">
import type { DnsChange, DnsRecord } from '@/types';

/** Avant et après de chaque entrée : signe et libellé, jamais la couleur seule. */
defineProps<{ changes: DnsChange[] }>();

const OPS = {
    create: { label: 'Ajout', class: 'text-brand' },
    update: { label: 'Modification', class: 'text-info' },
    delete: { label: 'Suppression', class: 'text-danger' },
};
const line = (r: DnsRecord) =>
    [
        r.priority !== null && r.priority !== undefined ? r.priority : null,
        r.content,
    ]
        .filter((v) => v !== null)
        .join(' ');
const meta = (r: DnsRecord) =>
    [
        r.ttl > 1 ? `TTL ${r.ttl}` : 'TTL auto',
        r.proxied ? 'proxy activé' : null,
        r.comment,
    ]
        .filter(Boolean)
        .join(', ');
</script>

<template>
    <ul class="divide-y rounded-md border">
        <li v-for="(c, i) in changes" :key="i" class="grid gap-2 p-3.5">
            <p class="flex flex-wrap items-baseline gap-x-2 text-[13px]">
                <span class="font-semibold" :class="OPS[c.op].class">{{
                    OPS[c.op].label
                }}</span>
                <span class="font-mono text-xs [overflow-wrap:anywhere]"
                    >{{ (c.after ?? c.before)?.type }}
                    {{ (c.after ?? c.before)?.name }}</span
                >
            </p>
            <div
                v-if="c.before"
                class="flex gap-2 rounded-sm bg-danger-soft px-2.5 py-2 text-xs text-danger"
            >
                <span aria-hidden="true" class="font-mono">−</span>
                <span class="sr-only">Avant :</span>
                <span class="min-w-0"
                    ><span class="block font-mono break-all">{{
                        line(c.before)
                    }}</span>{{ meta(c.before) }}</span
                >
            </div>
            <div
                v-if="c.after"
                class="flex gap-2 rounded-sm bg-mint px-2.5 py-2 text-xs text-brand"
            >
                <span aria-hidden="true" class="font-mono">+</span>
                <span class="sr-only">Après :</span>
                <span class="min-w-0"
                    ><span class="block font-mono break-all">{{
                        line(c.after)
                    }}</span>{{ meta(c.after) }}</span
                >
            </div>
        </li>
    </ul>
</template>
