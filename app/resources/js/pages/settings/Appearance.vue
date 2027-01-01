<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { LayoutGrid, List, Monitor, Moon, Sun } from '@lucide/vue';
import { computed } from 'vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import Segmented from '@/components/Segmented.vue';
import { useAppearance } from '@/composables/useAppearance';
import { update } from '@/routes/preferences';

const { appearance, updateAppearance } = useAppearance();
const theme = computed({ get: () => appearance.value, set: updateAppearance });
const page = usePage();
const view = computed({
    get: () => page.props.auth.user.preferences.view ?? 'grid',
    set: (value) =>
        router.patch(update().url, { view: value }, { preserveScroll: true }),
});
</script>

<template>
    <Head title="Apparence" />
    <Panel title="Apparence">
        <Row title="Thème" text="Enregistré dans ce navigateur.">
            <Segmented
                v-model="theme"
                label="Thème"
                :options="[
                    { value: 'light', label: 'Clair', icon: Sun },
                    { value: 'dark', label: 'Sombre', icon: Moon },
                    { value: 'system', label: 'Système', icon: Monitor },
                ]"
            />
        </Row>
        <Row
            title="Affichage des domaines"
            text="Enregistré dans ton compte, sur tous tes appareils."
        >
            <Segmented
                v-model="view"
                label="Affichage des domaines"
                :options="[
                    { value: 'grid', label: 'Grille', icon: LayoutGrid },
                    { value: 'table', label: 'Tableau', icon: List },
                ]"
            />
        </Row>
    </Panel>
</template>
