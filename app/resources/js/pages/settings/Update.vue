<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import Notice from '@/components/Notice.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { ago, dateTime } from '@/lib/format';
import { json } from '@/lib/http';
import { installUpdate } from '@/lib/update';
import { check as checkRoute, state as stateRoute } from '@/routes/update';

type State = {
    status: 'queued' | 'backup' | 'deploying' | 'done' | 'failed';
    from: string;
    to: string;
    message: string | null;
    at: string;
};
const props = defineProps<{
    current: string;
    available: string | null;
    check: {
        at: string;
        latest: string | null;
        branch: string | null;
        server: string | null;
        backup: boolean;
        manual?: boolean;
        error: string | null;
    } | null;
    state: State | null;
}>();

const STEPS = {
    queued: 'Préparation de la mise à jour.',
    backup: 'Sauvegarde de la base en cours.',
    deploying:
        'Installation en cours. DomainPilot redémarre : quelques secondes de coupure sont normales.',
};
const live = ref(props.state);
watch(
    () => props.state,
    (s) => (live.value = s),
);
const step = computed(() =>
    live.value && live.value.status in STEPS
        ? STEPS[live.value.status as keyof typeof STEPS]
        : null,
);
const COMMANDS = [
    ['Sauvegarder la base et les aperçus', 'bin/sauvegarde.sh creer'],
    [
        'Télécharger puis démarrer la nouvelle version',
        'docker compose pull && docker compose up -d --no-build --wait',
    ],
] as const;
const checking = ref(false);
/** Version illisible, mais le serveur et la sauvegarde sont en place : on peut installer la branche. */
const blind = computed(
    () =>
        props.check !== null &&
        props.check.latest === null &&
        props.check.branch !== null,
);
const canInstall = computed(
    () =>
        !step.value &&
        props.check?.backup === true &&
        (props.available !== null || blind.value),
);

let timer: ReturnType<typeof setTimeout> | undefined;
/** Deux minutes sans réponse : le redémarrage n'a pas abouti, ou la session a expiré. */
const misses = ref(0);
const stuck = computed(() => step.value !== null && misses.value >= 30);
const reload = () => window.location.reload();
async function follow() {
    try {
        live.value = await json<State | null>(stateRoute());
        misses.value = 0;
    } catch {
        // Le serveur redémarre : une prochaine lecture répondra.
        misses.value++;
    }

    if (step.value) {
        timer = setTimeout(follow, 4000);
    } else if (live.value?.status === 'done') {
        window.location.reload();
    }
}
watch(
    step,
    (now, before) => {
        if (now && !before) {
            clearTimeout(timer);
            timer = setTimeout(follow, 2000);
        }
    },
    { immediate: true },
);
onUnmounted(() => clearTimeout(timer));

function look() {
    router.post(
        checkRoute().url,
        {},
        {
            preserveScroll: true,
            onStart: () => (checking.value = true),
            onFinish: () => (checking.value = false),
        },
    );
}

const install = () =>
    installUpdate(
        props.check?.latest ?? null,
        props.available
            ? `la version ${props.available}`
            : `la branche ${props.check?.branch}`,
    );
</script>

<template>
    <Head title="Mise à jour" />
    <Panel
        title="Mise à jour"
        :text="
            check?.manual
                ? 'Installation par Docker, sans Dokploy connecté : la mise à jour se lance sur ton serveur.'
                : 'Par le Dokploy qui héberge DomainPilot, ou par les images publiées.'
        "
    >
        <Row
            :title="`Version ${current}`"
            :text="
                available
                    ? `La version ${available} est disponible.`
                    : check?.latest
                      ? 'DomainPilot est à jour.'
                      : 'Version installée.'
            "
        >
            <Button
                variant="outline"
                :disabled="checking || step !== null"
                @click="look"
                ><Spinner v-if="checking" />Vérifier</Button
            >
            <Button v-if="canInstall" @click="install">{{
                available ? 'Mettre à jour' : 'Installer la dernière version'
            }}</Button>
        </Row>
        <p v-if="available" class="mt-2 text-[13px]">
            <a
                :href="`${$page.props.source}/releases/tag/v${available}`"
                target="_blank"
                rel="noreferrer"
                class="rounded-sm font-medium text-brand underline underline-offset-2 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >Voir les nouveautés de la version {{ available }}</a
            >
        </p>
        <Row
            v-if="check?.server"
            title="Hébergement"
            :text="`${check.server}, branche ${check.branch ?? 'inconnue'}`"
        />
        <Row
            v-if="check?.server"
            title="Sauvegarde avant mise à jour"
            :text="
                check.backup
                    ? 'Faite par Dokploy, vers ton stockage S3.'
                    : 'Aucune sauvegarde de la base n’est réglée dans Dokploy : ajoute-la dans l’onglet Backups du service, puis vérifie à nouveau.'
            "
        />
        <section
            v-if="check?.manual"
            class="mt-5 grid gap-4 border-t pt-5"
            aria-labelledby="commandes"
        >
            <h3 id="commandes" class="text-[13px] font-semibold">
                Sur ton serveur, dans le dossier d’installation
            </h3>
            <div v-for="[label, command] in COMMANDS" :key="command">
                <p class="text-xs text-muted-foreground">{{ label }}</p>
                <div
                    class="mt-1.5 flex items-center gap-2 rounded-md bg-muted py-1.5 pr-1.5 pl-3"
                >
                    <code
                        class="min-w-0 flex-1 text-xs [overflow-wrap:anywhere]"
                        >{{ command }}</code
                    >
                    <CopyButton :value="command" :name="label" />
                </div>
            </div>
            <p class="text-xs leading-relaxed text-muted-foreground">
                Ces commandes valent pour l’installation Compose avec les images
                publiées. Si tu as fixé DOMAINPILOT_VERSION, change-la d’abord.
                Avec docker run, recrée chaque conteneur avec la nouvelle image.
                Si un Dokploy héberge DomainPilot, connecte-le et synchronise-le
                pour mettre à jour d’ici.
            </p>
        </section>
        <p class="mt-4 text-xs text-muted-foreground">
            {{
                check
                    ? `Dernière vérification ${ago(check.at)}.`
                    : 'Aucune vérification pour le moment.'
            }}
        </p>
        <div aria-live="polite">
            <Notice v-if="stuck" tone="warn" class="mt-4">
                DomainPilot ne répond toujours pas. Recharge la page. Si elle ne
                s’affiche pas, vérifie le déploiement dans Dokploy.
                <Button
                    variant="outline"
                    size="sm"
                    class="mt-3 block"
                    @click="reload"
                    >Recharger</Button
                >
            </Notice>
            <Notice v-else-if="step" class="mt-4">
                <span class="inline-flex items-center gap-2"
                    ><Spinner class="shrink-0" />{{ step }}</span
                >
            </Notice>
            <Notice
                v-else-if="live?.status === 'failed'"
                tone="warn"
                class="mt-4"
            >
                {{ live.message }} ({{ dateTime(live.at) }})
            </Notice>
            <Notice v-else-if="live?.status === 'done'" class="mt-4">
                Mise à jour vers {{ live.to }} terminée le
                {{ dateTime(live.at) }}.
            </Notice>
            <Notice v-if="check?.error && !step" tone="warn" class="mt-4">{{
                check.error
            }}</Notice>
        </div>
    </Panel>
</template>
