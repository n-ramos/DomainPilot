<script setup lang="ts">
import { useId } from 'vue';

/** Libellé, champ, aide et erreur reliés. Le champ reçoit id et attributs par le slot. */
const props = defineProps<{
    label: string;
    hint?: string;
    error?: string;
    optional?: boolean;
}>();
const id = useId();
</script>

<template>
    <div class="grid content-start gap-1.5">
        <label :for="id" class="text-[13px] font-medium"
            >{{ label
            }}<span
                v-if="props.optional"
                class="font-normal text-muted-foreground"
            >
                (facultatif)</span
            ></label
        >
        <!-- En objet : Vue convertit en camelCase les props nommées d'un slot, et « ariaDescribedby » n'a aucun effet. -->
        <slot
            v-bind="{
                id,
                'aria-invalid': error ? true : undefined,
                'aria-describedby': error || hint ? `${id}-aide` : undefined,
            }"
        />
        <p
            v-if="error || hint"
            :id="`${id}-aide`"
            class="text-xs leading-relaxed"
            :class="error ? 'font-medium text-danger' : 'text-muted-foreground'"
        >
            {{ error || hint }}
        </p>
    </div>
</template>
