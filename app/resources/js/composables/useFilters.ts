import { router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { reactive, ref, watch } from 'vue';

/** Filtres portés par l'adresse : partageables et conservés au retour arrière. */
export function useFilters<K extends string>(
    keys: readonly K[],
    initial: Partial<Record<string, string | null>>,
    only: string[],
) {
    const filters = reactive(
        Object.fromEntries(keys.map((k) => [k, initial[k] ?? ''])),
    ) as Record<K, string>;
    const loading = ref(false);

    const run = () =>
        router.get(
            location.pathname,
            Object.fromEntries(
                Object.entries(filters as Record<string, string>).filter(
                    ([, v]) => v !== '',
                ),
            ),
            {
                only,
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => (loading.value = true),
                onFinish: () => (loading.value = false),
            },
        );
    watch(filters, useDebounceFn(run, 250));

    const reset = () => {
        for (const k of keys) {
            filters[k] = '';
        }
    };

    return { filters, loading, reset };
}
