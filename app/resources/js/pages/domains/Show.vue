<script setup lang="ts">
import { Link, router, usePoll } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    ArrowLeft,
    Ellipsis,
    ExternalLink,
    RefreshCw,
    Settings2,
    Trash2,
} from '@lucide/vue';
import { computed, onMounted, useTemplateRef } from 'vue';
import MailTab from '@/components/domain/tabs/MailTab.vue';
import MonitoringTab from '@/components/domain/tabs/MonitoringTab.vue';
import PreviewTab from '@/components/domain/tabs/PreviewTab.vue';
import ProtectionTab from '@/components/domain/tabs/ProtectionTab.vue';
import RoutesTab from '@/components/domain/tabs/RoutesTab.vue';
import SeoTab from '@/components/domain/tabs/SeoTab.vue';
import SummaryTab from '@/components/domain/tabs/SummaryTab.vue';
import Notice from '@/components/Notice.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import ZoneEditor from '@/components/zone/ZoneEditor.vue';
import { confirm, secure } from '@/composables/useDialogs';
import { cardStatus, domainTab } from '@/lib/domain';
import { ENVIRONMENTS } from '@/lib/format';
import { archive, check, destroy, index } from '@/routes/domains';
import { show as operation } from '@/routes/operations';
import { edit } from '@/routes/wizard';
import type { DomainPage } from '@/types';

const props = defineProps<DomainPage>();

usePoll(30_000);
// Sur mobile, la barre défile : l'onglet courant doit être visible à l'arrivée.
const tabs = useTemplateRef('tabs');
onMounted(() => {
    const active = tabs.value?.querySelector<HTMLElement>('[aria-current]');

    if (tabs.value && active) {
        tabs.value.scrollLeft =
            active.offsetLeft -
            (tabs.value.clientWidth - active.clientWidth) / 2;
    }
});
const TABS = [
    ['resume', 'Résumé'],
    ['routes', 'Routes'],
    ['messagerie', 'Messagerie'],
    ['protection', 'Protection'],
    ['seo', 'SEO'],
    ['monitoring', 'Monitoring'],
    ['zone', 'Zone DNS'],
    ['apercu', 'Aperçu'],
] as const;
const panels = {
    resume: SummaryTab,
    routes: RoutesTab,
    messagerie: MailTab,
    protection: ProtectionTab,
    seo: SeoTab,
    monitoring: MonitoringTab,
    zone: ZoneEditor,
    apercu: PreviewTab,
};
const panel = computed(() => panels[props.tab as keyof typeof panels]);
const pending = computed(() =>
    props.operations.find((o) =>
        ['action_required', 'failed', 'running', 'waiting', 'queued'].includes(
            o.status,
        ),
    ),
);
const site = computed(() =>
    props.hosts.find((h) => h.target !== 'none' && !h.redirect_to),
);

async function toggleArchive() {
    const archived = props.card.archived;

    if (
        archived ||
        (await confirm({
            title: `Archiver ${props.domain.unicode} ?`,
            text: 'La surveillance s’arrête et la fiche sort des listes. Rien ne change chez tes fournisseurs, le domaine reste actif.',
            action: 'Archiver la fiche',
        }))
    ) {
        router.post(archive(props.domain.id).url);
    }
}

async function remove() {
    if (
        await confirm({
            title: 'Retirer cette fiche de DomainPilot ?',
            text: 'L’historique, les mesures et les aperçus sont effacés ici. Le domaine, sa zone DNS, ses applications et ses emails restent en place chez tes fournisseurs.',
            action: 'Retirer la fiche',
            destructive: true,
            typed: props.domain.unicode,
        })
    ) {
        await secure(() =>
            router.delete(destroy(props.domain.id).url, {
                data: { confirm: props.domain.unicode },
            }),
        );
    }
}
</script>

<template>
    <div class="-mb-2">
        <Button as-child variant="ghost" size="sm" class="-ml-2.5">
            <Link :href="index()"><ArrowLeft />Domaines</Link>
        </Button>
    </div>
    <PageHeader
        :title="domain.unicode"
        :text="
            [
                card.project?.name,
                domain.client,
                ENVIRONMENTS[domain.environment],
                domain.unicode !== domain.fqdn ? domain.fqdn : null,
            ]
                .filter(Boolean)
                .join(' · ')
        "
    >
        <template #tag><StatusTag v-bind="cardStatus(card)" /></template>
        <Button v-if="site" as-child variant="outline">
            <a
                :href="`https://${site.fqdn}`"
                target="_blank"
                rel="noopener noreferrer"
                ><ExternalLink />Ouvrir le site</a
            >
        </Button>
        <Button v-if="can.own && !card.archived" as-child variant="outline">
            <Link :href="edit(domain.id)"><Settings2 />Configurer</Link>
        </Button>
        <DropdownMenu v-if="can.edit">
            <DropdownMenuTrigger as-child>
                <Button
                    variant="outline"
                    size="icon"
                    aria-label="Autres actions"
                    ><Ellipsis
                /></Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="min-w-52">
                <DropdownMenuItem @select="router.post(check(domain.id).url)"
                    ><RefreshCw />Relancer les contrôles</DropdownMenuItem
                >
                <template v-if="can.own">
                    <DropdownMenuItem @select="toggleArchive"
                        ><component
                            :is="card.archived ? ArchiveRestore : Archive"
                        />{{
                            card.archived ? 'Réactiver' : 'Archiver'
                        }}</DropdownMenuItem
                    >
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" @select="remove"
                        ><Trash2 />Retirer la fiche</DropdownMenuItem
                    >
                </template>
            </DropdownMenuContent>
        </DropdownMenu>
    </PageHeader>

    <Notice
        v-if="pending"
        :tone="
            pending.status === 'failed'
                ? 'danger'
                : pending.status === 'action_required'
                  ? 'warn'
                  : 'info'
        "
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <span
                ><b class="font-semibold">{{ pending.title }}</b>&ensp;{{
                    pending.status === 'failed'
                        ? 'Une étape a échoué. Les étapes réussies sont conservées.'
                        : pending.status === 'action_required'
                          ? 'Une action de ta part est attendue.'
                          : 'L’opération avance en arrière-plan.'
                }}</span
            >
            <Link
                :href="operation(pending.id)"
                class="font-semibold underline underline-offset-4"
                >Voir le suivi</Link
            >
        </div>
    </Notice>

    <nav
        ref="tabs"
        aria-label="Sections du domaine"
        class="relative -mx-4 flex gap-1 overflow-x-auto px-4 min-[851px]:mx-0 min-[851px]:px-0"
    >
        <Link
            v-for="[key, label] in TABS"
            :key="key"
            :href="domainTab(domain.id, key)"
            preserve-scroll
            preserve-state
            :aria-current="tab === key ? 'page' : undefined"
            class="flex h-9.5 items-center rounded-md px-3.5 text-[13px] font-medium whitespace-nowrap text-muted-foreground outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset aria-[current=page]:bg-mint aria-[current=page]:font-semibold aria-[current=page]:text-brand pointer-coarse:h-11"
            >{{ label }}</Link
        >
    </nav>

    <component :is="panel" :key="tab" v-bind="props" />
</template>
