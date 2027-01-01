<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import SitesPanel from '@/components/domain/SitesPanel.vue';
import SiteThumb from '@/components/domain/SiteThumb.vue';
import Field from '@/components/Field.vue';
import Panel from '@/components/Panel.vue';
import Row from '@/components/Row.vue';
import SelectBox from '@/components/SelectBox.vue';
import StatusTag from '@/components/StatusTag.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import UptimeBars from '@/components/UptimeBars.vue';
import { domainTab, expiry } from '@/lib/domain';
import {
    ago,
    date,
    dateTime,
    ENVIRONMENTS,
    money,
    percent,
    plural,
    SERVICES,
    state,
} from '@/lib/format';
import { update } from '@/routes/domains';
import { show as operation } from '@/routes/operations';
import type { DomainPage, ServiceKey } from '@/types';

defineOptions({ inheritAttrs: false });
const props = defineProps<DomainPage>();

const editing = ref(false);
const d = computed(() => props.domain);
const form = useForm({
    client: '',
    notes: '',
    tags: '',
    environment: '',
    registrar_label: '',
    expires_at: '',
    auto_renew: null as boolean | null,
    purchase_price: '',
    renewal_price: '',
    currency: '',
    project_id: null as number | null,
});

function open() {
    Object.assign(form, {
        client: d.value.client ?? '',
        notes: d.value.notes ?? '',
        tags: (d.value.tags ?? []).join(', '),
        environment: d.value.environment,
        registrar_label: d.value.registrar_label ?? '',
        expires_at: d.value.expires_at?.slice(0, 10) ?? '',
        auto_renew: d.value.auto_renew,
        purchase_price: d.value.purchase_price ?? '',
        renewal_price: d.value.renewal_price ?? '',
        currency: d.value.currency ?? 'EUR',
        project_id: d.value.project_id,
    });
    form.clearErrors();
    editing.value = true;
}

const save = () =>
    form
        .transform((data) => ({
            ...data,
            tags: data.tags
                .split(',')
                .map((t) => t.trim())
                .filter(Boolean),
            currency: data.currency.toUpperCase() || null,
        }))
        .submit(update(d.value.id), {
            preserveScroll: true,
            onSuccess: () => (editing.value = false),
        });

const TAB_OF: Partial<Record<ServiceKey, string>> = {
    search_console: 'seo',
    monitoring: 'monitoring',
    preview: 'apercu',
    alerts: 'monitoring',
};
const services = computed(() =>
    (Object.keys(SERVICES) as ServiceKey[])
        .filter((k) => d.value.services?.[k] || props.states[k])
        .map((k) => ({
            key: k,
            ...SERVICES[k],
            message: props.states[k]?.message,
            // Surveillance, alertes et aperçus vivent ici : activés veut dire actifs.
            status:
                props.states[k]?.state ??
                (['monitoring', 'alerts', 'preview'].includes(k)
                    ? 'active'
                    : 'pending'),
            href: domainTab(d.value.id, TAB_OF[k] ?? 'protection'),
        })),
);
const nameservers = computed(() => {
    const wanted = d.value.expected_nameservers;
    const current = d.value.nameservers ?? [];

    return wanted.length &&
        [...wanted].sort().join() !== [...current].sort().join()
        ? `Attendus : ${wanted.join(', ')}`
        : null;
});
</script>

<template>
    <div
        class="grid grid-cols-1 items-start gap-5 xl:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]"
    >
        <div class="flex min-w-0 flex-col gap-5">
            <SitesPanel v-bind="props" />
            <Panel title="Fiche">
                <template #actions>
                    <Button
                        v-if="can.edit && !editing"
                        variant="outline"
                        size="sm"
                        @click="open"
                        >Modifier</Button
                    >
                </template>
                <form v-if="editing" class="grid gap-5" @submit.prevent="save">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field
                            v-if="can.own"
                            v-slot="f"
                            label="Projet"
                            optional
                            hint="Le projet décide qui peut voir ce domaine."
                            :error="form.errors.project_id"
                        >
                            <SelectBox
                                v-bind="f"
                                v-model="form.project_id"
                                :options="[
                                    { value: null, label: 'Aucun projet' },
                                    ...projects.map((p) => ({
                                        value: p.id,
                                        label: p.name,
                                    })),
                                ]"
                            />
                        </Field>
                        <Field
                            v-slot="f"
                            label="Client"
                            optional
                            :error="form.errors.client"
                        >
                            <Input
                                v-bind="f"
                                v-model="form.client"
                                maxlength="120"
                            />
                        </Field>
                        <Field
                            v-slot="f"
                            label="Environnement"
                            :error="form.errors.environment"
                        >
                            <SelectBox
                                v-bind="f"
                                v-model="form.environment"
                                :options="
                                    Object.entries(ENVIRONMENTS).map(
                                        ([value, label]) => ({ value, label }),
                                    )
                                "
                            />
                        </Field>
                        <Field
                            v-slot="f"
                            label="Étiquettes"
                            optional
                            hint="Séparées par des virgules."
                            :error="form.errors.tags"
                        >
                            <Input v-bind="f" v-model="form.tags" />
                        </Field>
                    </div>
                    <fieldset class="grid gap-4 border-t pt-5">
                        <legend class="sr-only">Renouvellement</legend>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field
                                v-if="!domain.registrar_id"
                                v-slot="f"
                                label="Registrar"
                                optional
                                :error="form.errors.registrar_label"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="form.registrar_label"
                                    maxlength="80"
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Expiration"
                                optional
                                :error="form.errors.expires_at"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="form.expires_at"
                                    type="date"
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Renouvellement"
                                hint="Information de suivi : le réglage réel se fait chez le registrar."
                                :error="form.errors.auto_renew"
                            >
                                <SelectBox
                                    v-bind="f"
                                    v-model="form.auto_renew"
                                    :options="
                                        [
                                            {
                                                value: null,
                                                label: 'Non renseigné',
                                            },
                                            {
                                                value: true,
                                                label: 'Automatique',
                                            },
                                            { value: false, label: 'Manuel' },
                                        ] as any
                                    "
                                />
                            </Field>
                            <Field
                                v-slot="f"
                                label="Prix de renouvellement"
                                optional
                                :error="
                                    form.errors.renewal_price ??
                                    form.errors.currency
                                "
                            >
                                <div class="flex gap-2">
                                    <Input
                                        v-bind="f"
                                        v-model="form.renewal_price"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        inputmode="decimal"
                                    />
                                    <Input
                                        v-model="form.currency"
                                        aria-label="Devise"
                                        maxlength="3"
                                        class="w-20 shrink-0 uppercase"
                                    />
                                </div>
                            </Field>
                            <Field
                                v-slot="f"
                                label="Prix d’achat"
                                optional
                                :error="form.errors.purchase_price"
                            >
                                <Input
                                    v-bind="f"
                                    v-model="form.purchase_price"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputmode="decimal"
                                />
                            </Field>
                        </div>
                    </fieldset>
                    <Field
                        v-slot="f"
                        label="Notes"
                        optional
                        :error="form.errors.notes"
                    >
                        <textarea
                            v-bind="f"
                            v-model="form.notes"
                            rows="3"
                            maxlength="5000"
                            class="control h-auto! py-2.5"
                        />
                    </Field>
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            @click="editing = false"
                            >Annuler</Button
                        >
                        <Button type="submit" :disabled="form.processing"
                            >Enregistrer la fiche</Button
                        >
                    </div>
                </form>
                <template v-else>
                    <Row
                        title="Registrar"
                        :text="
                            domain.privacy === null
                                ? null
                                : domain.privacy
                                  ? 'Coordonnées masquées dans le WHOIS'
                                  : 'Coordonnées visibles dans le WHOIS'
                        "
                        >{{ card.registrar }}</Row
                    >
                    <Row
                        title="Expiration"
                        :text="
                            domain.auto_renew === null
                                ? 'Renouvellement non renseigné'
                                : domain.auto_renew
                                  ? 'Renouvellement automatique'
                                  : 'Renouvellement manuel'
                        "
                    >
                        <span class="whitespace-nowrap tabular-nums">{{
                            date(domain.expires_at)
                        }}</span>
                        <StatusTag
                            v-if="expiry(domain.expires_at).soon"
                            :label="expiry(domain.expires_at).label"
                            :tone="domain.auto_renew ? 'info' : 'warn'"
                        />
                    </Row>
                    <Row
                        title="Coût annuel"
                        :text="
                            domain.purchase_price
                                ? `Achat ${money(domain.purchase_price, domain.currency ?? 'EUR')}`
                                : null
                        "
                        ><span class="whitespace-nowrap tabular-nums">{{
                            money(
                                domain.renewal_price,
                                domain.currency ?? 'EUR',
                            )
                        }}</span></Row
                    >
                    <Row
                        title="DNS"
                        :text="
                            nameservers ??
                            (domain.nameservers?.join(', ') ||
                                'Serveurs de noms non relevés')
                        "
                    >
                        <StatusTag
                            v-if="nameservers"
                            label="Délégation à changer"
                            tone="warn"
                        />
                        {{ domain.dns_provider }}
                    </Row>
                    <Row
                        title="Hébergement"
                        :text="
                            card.sites
                                ? plural(card.sites, 'site')
                                : 'Domaine sans site associé'
                        "
                        >{{ card.server ?? '—' }}</Row
                    >
                    <Row title="Messagerie" text="Envoi transactionnel">
                        <StatusTag v-if="card.mail" :value="card.mail" />
                        {{ card.mail ? 'Resend' : 'Aucune' }}
                    </Row>
                    <Row v-if="card.tags.length" title="Étiquettes">
                        <StatusTag
                            v-for="t in card.tags"
                            :key="t"
                            :label="t"
                            tone="off"
                        />
                    </Row>
                    <p
                        v-if="domain.notes"
                        class="mt-4 rounded-md bg-muted p-3.5 text-[13px] leading-relaxed whitespace-pre-line"
                    >
                        {{ domain.notes }}
                    </p>
                </template>
            </Panel>

            <Panel title="Services">
                <Row
                    v-for="s in services"
                    :key="s.key"
                    :title="s.label"
                    :text="s.message ?? s.hint"
                >
                    <StatusTag
                        :value="s.status"
                        :label="
                            s.key === 'turnstile' &&
                            s.status === 'action_required'
                                ? 'Intégration requise'
                                : undefined
                        "
                    />
                    <Button as-child variant="ghost" size="sm"
                        ><Link :href="s.href" :aria-label="`Gérer ${s.label}`"
                            >Gérer</Link
                        ></Button
                    >
                </Row>
                <p
                    v-if="!services.length"
                    class="text-[13px] leading-relaxed text-muted-foreground"
                >
                    Aucun service activé. Le domaine est simplement réservé et
                    suivi ; tu peux en ajouter à tout moment.
                </p>
            </Panel>
        </div>

        <div class="flex min-w-0 flex-col gap-5">
            <section
                v-if="hosts.length"
                class="overflow-hidden panel"
                aria-label="Aperçu et disponibilité"
            >
                <Link
                    :href="domainTab(domain.id, 'apercu')"
                    class="block border-b outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
                >
                    <span class="sr-only">Aperçus de {{ domain.unicode }}</span>
                    <SiteThumb :card="card" />
                </Link>
                <div class="grid gap-3 p-4 sm:p-5">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 class="text-sm font-semibold">Disponibilité</h2>
                        <span class="font-semibold tabular-nums">{{
                            percent(card.uptime)
                        }}</span>
                    </div>
                    <UptimeBars
                        :bars="card.bars"
                        :label="`Disponibilité de ${domain.unicode} sur 24 heures`"
                    />
                    <p class="text-xs text-muted-foreground">
                        24 dernières heures. Moyenne sur 30 jours<template
                            v-if="card.ssl_expires_at"
                            >, certificat valide jusqu’au
                            {{ date(card.ssl_expires_at) }}</template
                        >.
                    </p>
                </div>
            </section>
            <Panel v-if="operations.length" title="Opérations">
                <Row
                    v-for="o in operations"
                    :key="o.id"
                    :title="o.title"
                    :text="dateTime(o.created_at)"
                >
                    <Link
                        :href="operation(o.id)"
                        :aria-label="`${o.title} : ${state(o.status).label}`"
                        ><StatusTag :value="o.status"
                    /></Link>
                </Row>
            </Panel>
            <Panel title="Activité">
                <ul class="divide-y">
                    <li
                        v-for="a in activity ?? []"
                        :key="a.id"
                        class="flex items-baseline justify-between gap-4 py-2.5 text-[13px] first:pt-0 last:pb-0"
                    >
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{
                            a.summary
                        }}</span>
                        <span
                            class="shrink-0 text-xs whitespace-nowrap text-muted-foreground"
                            >{{ ago(a.at) }}</span
                        >
                    </li>
                </ul>
                <p
                    v-if="!activity?.length"
                    class="text-[13px] text-muted-foreground"
                >
                    Aucun événement pour l’instant.
                </p>
            </Panel>
            <p class="px-1 text-xs text-muted-foreground">
                Suivi depuis le {{ date(domain.created_at) }},
                {{ plural(hosts.length, 'hôte') }}.
            </p>
        </div>
    </div>
</template>
