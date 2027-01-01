<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{ status: number }>();
const text = computed(
    () =>
        (
            {
                403: [
                    'Accès refusé',
                    'Ton compte n’a pas les droits pour cette page. Demande au propriétaire de l’espace.',
                ],
                404: [
                    'Page introuvable',
                    'L’adresse est fausse, ou cet élément n’est pas partagé avec toi.',
                ],
                429: [
                    'Trop de demandes',
                    'Attends une minute avant de réessayer.',
                ],
                503: [
                    'Maintenance en cours',
                    'DomainPilot revient dans un instant.',
                ],
            } as Record<number, [string, string]>
        )[props.status] ?? [
            'Erreur du serveur',
            'L’erreur est enregistrée dans les journaux du serveur. Tes données n’ont pas changé.',
        ],
);
</script>

<template>
    <Head :title="text[0]" />
    <main
        class="flex min-h-dvh flex-col items-center justify-center bg-background p-6 text-center"
    >
        <p class="text-[13px] font-medium text-muted-foreground tabular-nums">
            {{ status }}
        </p>
        <h1 class="mt-2 text-2xl font-[650]">{{ text[0] }}</h1>
        <p
            class="mt-2 mb-6 max-w-sm text-[13px] leading-relaxed text-muted-foreground"
        >
            {{ text[1] }}
        </p>
        <Button as-child><Link href="/">Revenir à l’accueil</Link></Button>
    </main>
</template>
