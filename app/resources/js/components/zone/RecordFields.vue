<script setup lang="ts">
import { computed } from 'vue';
import Field from '@/components/Field.vue';
import SelectBox from '@/components/SelectBox.vue';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import type { DnsType } from '@/types';

export type Draft = {
    type: DnsType;
    name: string;
    content: string;
    ttl: number;
    priority: number | null;
    proxied: boolean;
    comment: string;
};

const draft = defineModel<Draft>({ required: true });
const props = defineProps<{
    fqdn: string;
    proxy: boolean;
    errors: Record<string, string>;
}>();

const TYPES: Record<
    DnsType,
    { hint: string; placeholder: string; label: string }
> = {
    A: {
        label: 'Adresse IPv4',
        hint: 'Relie un nom à un serveur.',
        placeholder: '203.0.113.10',
    },
    AAAA: {
        label: 'Adresse IPv6',
        hint: 'Relie un nom à un serveur en IPv6.',
        placeholder: '2001:db8::10',
    },
    CNAME: {
        label: 'Nom cible',
        hint: 'Fait suivre un nom vers un autre.',
        placeholder: 'app.exemple.fr',
    },
    MX: {
        label: 'Serveur de messagerie',
        hint: 'Reçoit les emails du domaine.',
        placeholder: 'mx.exemple.fr',
    },
    TXT: {
        label: 'Texte',
        hint: 'SPF, DKIM, DMARC et vérifications.',
        placeholder: 'v=spf1 include:_spf.exemple.fr ~all',
    },
    CAA: {
        label: 'Valeur',
        hint: 'Limite les autorités de certification.',
        placeholder: '0 issue "letsencrypt.org"',
    },
    SRV: {
        label: 'Cible',
        hint: 'Annonce un service, avec port et poids.',
        placeholder: 'sip.exemple.fr',
    },
    NS: {
        label: 'Serveur de noms',
        hint: 'Délègue un sous-domaine.',
        placeholder: 'ns1.exemple.fr',
    },
};
const info = computed(() => TYPES[draft.value.type]);

/** SRV : « poids port cible » dans une seule valeur côté serveur. */
const srv = computed(() => {
    const [weight = '', port = '', target = ''] =
        draft.value.content.split(' ');

    return { weight, port, target };
});
const setSrv = (part: 'weight' | 'port' | 'target', value: string | number) => {
    const next = { ...srv.value, [part]: String(value).trim() };
    draft.value.content = `${next.weight} ${next.port} ${next.target}`;
};
const canProxy = computed(
    () => props.proxy && ['A', 'AAAA', 'CNAME'].includes(draft.value.type),
);
const ttls = computed(() =>
    [
        { value: 1, label: 'Automatique' },
        { value: 300, label: '5 minutes' },
        { value: 1800, label: '30 minutes' },
        { value: 3600, label: '1 heure' },
        { value: 10800, label: '3 heures' },
        { value: 86400, label: '1 jour' },
    ].concat(
        [1, 300, 1800, 3600, 10800, 86400].includes(draft.value.ttl)
            ? []
            : [
                  {
                      value: draft.value.ttl,
                      label: `${draft.value.ttl} secondes`,
                  },
              ],
    ),
);
</script>

<template>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field v-slot="f" label="Type" :hint="info.hint" :error="errors.type">
            <SelectBox
                v-bind="f"
                v-model="draft.type"
                :options="
                    (Object.keys(TYPES) as DnsType[]).map((t) => ({
                        value: t,
                        label: t,
                    }))
                "
            />
        </Field>
        <Field
            v-slot="f"
            label="Nom"
            :hint="`@ désigne ${fqdn}`"
            :error="errors.name"
        >
            <Input
                v-bind="f"
                v-model="draft.name"
                class="font-mono"
                autocapitalize="off"
                spellcheck="false"
                autocomplete="off"
                required
            />
        </Field>
        <template v-if="draft.type === 'SRV'">
            <Field v-slot="f" label="Poids">
                <Input
                    v-bind="f"
                    :model-value="srv.weight"
                    type="number"
                    min="0"
                    max="65535"
                    required
                    @update:model-value="setSrv('weight', $event)"
                />
            </Field>
            <Field v-slot="f" label="Port">
                <Input
                    v-bind="f"
                    :model-value="srv.port"
                    type="number"
                    min="0"
                    max="65535"
                    required
                    @update:model-value="setSrv('port', $event)"
                />
            </Field>
        </template>
        <Field
            v-slot="f"
            :label="info.label"
            class="sm:col-span-2"
            :error="errors.content"
        >
            <textarea
                v-if="draft.type === 'TXT'"
                v-bind="f"
                v-model="draft.content"
                rows="3"
                class="control h-auto! py-2.5 font-mono break-all sm:text-xs"
                :placeholder="info.placeholder"
                spellcheck="false"
                required
            />
            <Input
                v-else-if="draft.type === 'SRV'"
                v-bind="f"
                :model-value="srv.target"
                class="font-mono"
                :placeholder="info.placeholder"
                autocapitalize="off"
                spellcheck="false"
                required
                @update:model-value="setSrv('target', $event)"
            />
            <Input
                v-else
                v-bind="f"
                v-model="draft.content"
                class="font-mono"
                :placeholder="info.placeholder"
                autocapitalize="off"
                spellcheck="false"
                required
            />
        </Field>
        <Field
            v-if="['MX', 'SRV'].includes(draft.type)"
            v-slot="f"
            label="Priorité"
            hint="La plus petite valeur passe en premier."
            :error="errors.priority"
        >
            <Input
                v-bind="f"
                :model-value="draft.priority ?? ''"
                type="number"
                min="0"
                max="65535"
                required
                @update:model-value="
                    draft.priority = $event === '' ? null : Number($event)
                "
            />
        </Field>
        <Field v-slot="f" label="TTL" :error="errors.ttl">
            <SelectBox v-bind="f" v-model="draft.ttl" :options="ttls" />
        </Field>
        <Field v-slot="f" label="Commentaire" optional :error="errors.comment">
            <Input v-bind="f" v-model="draft.comment" maxlength="100" />
        </Field>
        <label
            v-if="canProxy"
            class="flex items-center justify-between gap-4 rounded-md bg-muted p-3.5 text-[13px] sm:col-span-2"
        >
            <span
                ><b class="block font-medium">Proxy Cloudflare</b
                ><span class="text-xs text-muted-foreground"
                    >Pour un site web uniquement, jamais pour la
                    messagerie.</span
                ></span
            >
            <Switch v-model="draft.proxied" />
        </label>
        <p
            v-if="errors.proxied"
            class="text-xs font-medium text-danger sm:col-span-2"
        >
            {{ errors.proxied }}
        </p>
    </div>
</template>
