<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import Panel from '@/components/Panel.vue';
import StatusTag from '@/components/StatusTag.vue';
import { domainTab, protection } from '@/lib/domain';
import { SERVICES } from '@/lib/format';
import type { Protection } from '@/types';

type Key = 'https_strict' | 'waf' | 'dnssec' | 'turnstile';
type State = { wanted: boolean; state: string | null; message: string | null };
defineProps<{
    domains: {
        id: number;
        unicode: string;
        protection: Protection;
        services: Record<Key, State>;
    }[];
}>();
const KEYS: Key[] = ['https_strict', 'waf', 'dnssec', 'turnstile'];
const tag = (s: State, k: Key) => ({
    value: s.state ?? (s.wanted ? 'pending' : 'disabled'),
    label:
        k === 'turnstile' && s.state === 'action_required'
            ? 'Intégration requise'
            : undefined,
});
</script>

<template>
    <PageHeader
        title="Sécurité"
        text="HTTPS, WAF, DNSSEC et anti-robot, domaine par domaine."
    />
    <Panel title="Protection des domaines" flush>
        <EmptyState
            v-if="!domains.length"
            :icon="ShieldCheck"
            title="Aucun domaine à protéger"
            text="Ajoute un domaine, puis choisis les protections adaptées à son usage."
            class="border-t"
        />
        <template v-else>
            <div class="hidden min-w-0 overflow-x-auto border-t md:block">
                <table class="w-full text-[13px]">
                    <thead>
                        <tr class="bg-muted text-xs text-muted-foreground">
                            <th
                                scope="col"
                                class="px-5 py-2.5 text-left font-medium"
                            >
                                Domaine
                            </th>
                            <th
                                v-for="k in KEYS"
                                :key="k"
                                scope="col"
                                class="px-4 py-2.5 text-left font-medium"
                            >
                                {{ SERVICES[k].label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="d in domains"
                            :key="d.id"
                            class="relative hover:bg-accent/60"
                        >
                            <td class="px-5 py-3.5">
                                <Link
                                    :href="domainTab(d.id, 'protection')"
                                    class="font-semibold [overflow-wrap:anywhere] outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    >{{ d.unicode }}</Link
                                >
                                <p class="text-xs text-muted-foreground">
                                    {{ protection(d.protection).hint }}
                                </p>
                            </td>
                            <td v-for="k in KEYS" :key="k" class="px-4 py-3.5">
                                <StatusTag
                                    v-bind="tag(d.services[k], k)"
                                    :title="d.services[k].message ?? undefined"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ul class="divide-y border-t md:hidden">
                <li v-for="d in domains" :key="d.id" class="p-4">
                    <Link
                        :href="domainTab(d.id, 'protection')"
                        class="font-semibold [overflow-wrap:anywhere]"
                        >{{ d.unicode }}</Link
                    >
                    <p class="text-xs text-muted-foreground">
                        {{ protection(d.protection).hint }}
                    </p>
                    <dl class="mt-3 grid gap-2.5 text-[13px]">
                        <div
                            v-for="k in KEYS"
                            :key="k"
                            class="flex items-center justify-between gap-3"
                        >
                            <dt class="text-muted-foreground">
                                {{ SERVICES[k].label }}
                            </dt>
                            <dd>
                                <StatusTag v-bind="tag(d.services[k], k)" />
                            </dd>
                        </div>
                    </dl>
                </li>
            </ul>
        </template>
    </Panel>
</template>
