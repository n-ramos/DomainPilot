<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { computed, ref, useId, useTemplateRef } from 'vue';

/** Courbe simple, lisible au clavier et au lecteur d'écran (tableau masqué). */
const props = defineProps<{
    points: { label: string; value: number }[];
    title: string;
    format: (value: number) => string;
}>();

const { width } = useElementSize(useTemplateRef('box'));
// Largeur réelle : les textes gardent leur taille quel que soit l'écran.
const W = computed(() => Math.max(240, width.value || 720));
const H = 180;
const P = { top: 12, right: 8, bottom: 22, left: 48 };
const hover = ref<number | null>(null);
const id = useId();

const max = computed(() => {
    const top = Math.max(1, ...props.points.map((p) => p.value));
    const step = 10 ** Math.floor(Math.log10(top));

    return Math.ceil(top / step) * step;
});
const x = (i: number) =>
    P.left +
    (i * (W.value - P.left - P.right)) / Math.max(1, props.points.length - 1);
const y = (v: number) =>
    H - P.bottom - (v / max.value) * (H - P.top - P.bottom);
const line = computed(() =>
    props.points
        .map(
            (p, i) =>
                `${i ? 'L' : 'M'}${x(i).toFixed(1)} ${y(p.value).toFixed(1)}`,
        )
        .join(''),
);
const area = computed(
    () =>
        `${line.value}L${x(props.points.length - 1).toFixed(1)} ${H - P.bottom}L${P.left} ${H - P.bottom}Z`,
);

function track(event: PointerEvent) {
    const box = (event.currentTarget as SVGElement).getBoundingClientRect();
    const at = ((event.clientX - box.left) / box.width) * W.value;
    const i = Math.round(
        ((at - P.left) / (W.value - P.left - P.right)) *
            (props.points.length - 1),
    );
    hover.value = Math.min(props.points.length - 1, Math.max(0, i));
}
</script>

<template>
    <figure ref="box" class="min-w-0">
        <figcaption
            :id="id"
            class="mb-2 flex items-baseline justify-between gap-3 text-[13px]"
        >
            <span class="font-semibold">{{ title }}</span>
            <span
                v-if="hover !== null && points[hover]"
                class="text-muted-foreground tabular-nums"
                >{{ points[hover].label }} ·
                <b class="font-semibold text-foreground">{{
                    format(points[hover].value)
                }}</b></span
            >
        </figcaption>
        <svg
            :viewBox="`0 0 ${W} ${H}`"
            :height="H"
            :aria-labelledby="id"
            role="img"
            class="w-full touch-pan-y"
            @pointermove="track"
            @pointerleave="hover = null"
        >
            <g class="fill-muted-foreground stroke-border text-[11px]">
                <template v-for="t in [0, 0.5, 1]" :key="t">
                    <line
                        :x1="P.left"
                        :x2="W - P.right"
                        :y1="y(max * t)"
                        :y2="y(max * t)"
                    />
                    <text
                        :x="P.left - 8"
                        :y="y(max * t) + 4"
                        text-anchor="end"
                        stroke="none"
                    >
                        {{ format(max * t) }}
                    </text>
                </template>
                <text :x="P.left" :y="H - 5" stroke="none">
                    {{ points[0]?.label }}
                </text>
                <text
                    :x="W - P.right"
                    :y="H - 5"
                    text-anchor="end"
                    stroke="none"
                >
                    {{ points.at(-1)?.label }}
                </text>
            </g>
            <path :d="area" class="fill-up/10" />
            <path
                :d="line"
                class="fill-none stroke-up"
                stroke-width="2"
                stroke-linejoin="round"
            />
            <g v-if="hover !== null && points[hover]">
                <line
                    :x1="x(hover)"
                    :x2="x(hover)"
                    :y1="P.top"
                    :y2="H - P.bottom"
                    class="stroke-input"
                />
                <circle
                    :cx="x(hover)"
                    :cy="y(points[hover].value)"
                    r="4"
                    class="fill-up stroke-card"
                    stroke-width="2"
                />
            </g>
        </svg>
        <table class="sr-only">
            <caption>
                {{ title }}
            </caption>
            <tbody>
                <tr v-for="p in points" :key="p.label">
                    <th scope="row">{{ p.label }}</th>
                    <td>{{ format(p.value) }}</td>
                </tr>
            </tbody>
        </table>
    </figure>
</template>
