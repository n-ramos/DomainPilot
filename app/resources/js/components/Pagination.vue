<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';

defineProps<{ page: number; pages: number }>();

const url = usePage();

function to(n: number): string {
    const next = new URL(url.url, location.origin);
    next.searchParams.set('page', String(n));

    return next.pathname + next.search;
}
</script>

<template>
    <nav
        v-if="pages > 1"
        aria-label="Pagination"
        class="flex items-center justify-between gap-3 border-t px-4 py-3 sm:px-5"
    >
        <p class="text-[13px] text-muted-foreground tabular-nums">
            Page {{ page }} sur {{ pages }}
        </p>
        <div class="flex gap-2">
            <Button v-if="page > 1" as-child variant="outline" size="sm">
                <Link :href="to(page - 1)" preserve-scroll
                    ><ChevronLeft />Précédente</Link
                >
            </Button>
            <Button v-if="page < pages" as-child variant="outline" size="sm">
                <Link :href="to(page + 1)" preserve-scroll
                    >Suivante<ChevronRight
                /></Link>
            </Button>
        </div>
    </nav>
</template>
