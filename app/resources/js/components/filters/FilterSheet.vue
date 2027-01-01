<script setup lang="ts">
import { SlidersHorizontal } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';
import Field from '@/components/Field.vue';
import type { FilterGroup } from '@/components/filters/types';
import SelectBox from '@/components/SelectBox.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    groups: FilterGroup[];
    filters: Record<string, string>;
    /** Nombre de résultats en toutes lettres, relu à chaque changement. */
    result: string;
    loading: boolean;
}>();
const emit = defineEmits<{ set: [key: string, value: string] }>();

const wide = useMediaQuery('(min-width: 640px)');
const active = computed(
    () => props.groups.filter((g) => props.filters[g.key]).length,
);
/** Le focus va au panneau, pas au premier champ : sur téléphone, sa liste s'ouvrirait ou masquerait les autres. */
function focusPanel(event: Event) {
    event.preventDefault();
    (event.currentTarget as HTMLElement).focus();
}
const clear = () => props.groups.forEach((g) => emit('set', g.key, ''));
</script>

<template>
    <Sheet>
        <SheetTrigger as-child>
            <Button variant="outline"
                ><SlidersHorizontal />Filtres<span
                    v-if="active"
                    class="grid h-5 min-w-5 place-items-center rounded-full bg-mint px-1.5 text-[11px] font-semibold text-brand tabular-nums max-sm:text-[12px]"
                    >{{ active }}</span
                ></Button
            >
        </SheetTrigger>
        <SheetContent
            :side="wide ? 'right' : 'bottom'"
            @open-auto-focus="focusPanel"
            :class="
                wide
                    ? 'gap-0 outline-none'
                    : 'max-h-[85dvh] gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)] outline-none'
            "
        >
            <header class="shrink-0 border-b py-4 pr-12 pl-5">
                <SheetTitle class="text-[17px]">Filtres</SheetTitle>
                <SheetDescription class="mt-0.5 text-[13px]"
                    >La liste se met à jour à chaque choix.</SheetDescription
                >
            </header>
            <div
                class="grid min-h-0 flex-1 content-start gap-4 overflow-y-auto overscroll-contain p-5"
            >
                <Field
                    v-for="g in groups"
                    v-slot="f"
                    :key="g.key"
                    :label="g.label"
                >
                    <SelectBox
                        v-bind="f"
                        :model-value="filters[g.key]"
                        :options="[
                            { value: '', label: g.all ?? 'Tous' },
                            ...g.options,
                        ]"
                        @update:model-value="emit('set', g.key, $event ?? '')"
                    />
                </Field>
            </div>
            <footer class="flex shrink-0 gap-2 border-t p-4">
                <Button variant="outline" :disabled="!active" @click="clear"
                    >Tout effacer</Button
                >
                <SheetClose as-child>
                    <Button class="flex-1"
                        ><Spinner v-if="loading" /><span aria-live="polite"
                            >Voir {{ result }}</span
                        ></Button
                    >
                </SheetClose>
            </footer>
        </SheetContent>
    </Sheet>
</template>
