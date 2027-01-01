<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { login } from '@/routes';

defineOptions({
    layout: {
        title: 'Confidentialité',
        description: 'Ce que DomainPilot fait des données Google.',
    },
});

const SECTIONS = [
    {
        title: 'À quoi sert DomainPilot',
        text: 'DomainPilot est un outil privé et auto-hébergé de gestion de noms de domaine. L’inscription publique est fermée : seules les personnes invitées par son administrateur y ont accès.',
    },
    {
        title: 'Données Google utilisées',
        text: 'Après ton accord, DomainPilot lit l’adresse email du compte connecté, la liste de ses propriétés Search Console et leurs statistiques de recherche. À la demande de l’administrateur, il vérifie un domaine, l’ajoute à Search Console ou y soumet un sitemap.',
    },
    {
        title: 'Conservation et partage',
        text: 'Ces données restent sur le serveur de DomainPilot. Les jetons d’accès y sont chiffrés. Rien n’est vendu, transmis à des tiers, utilisé pour de la publicité ou pour entraîner une intelligence artificielle.',
    },
    {
        title: 'Retirer l’accès',
        text: 'Retirer la connexion dans DomainPilot efface les jetons. L’accès se révoque aussi à tout moment depuis les paramètres de sécurité du compte Google. Pour effacer les statistiques déjà lues, adresse-toi à l’administrateur, dont l’adresse figure sur l’écran d’autorisation Google.',
    },
];
</script>

<template>
    <Head title="Confidentialité" />
    <div class="grid gap-5 text-[13px] leading-relaxed">
        <section v-for="s in SECTIONS" :key="s.title">
            <h2 class="mb-1 font-semibold">{{ s.title }}</h2>
            <p class="text-muted-foreground">{{ s.text }}</p>
        </section>
        <p class="text-muted-foreground">
            L’utilisation des informations reçues des API Google respecte les
            <a
                class="underline underline-offset-4"
                href="https://developers.google.com/terms/api-services-user-data-policy"
                rel="noreferrer"
                >règles de Google sur les données utilisateur</a
            >, y compris les exigences d’utilisation limitée.
        </p>
        <Link :href="login()" class="underline underline-offset-4"
            >Retour à la connexion</Link
        >
    </div>
</template>
