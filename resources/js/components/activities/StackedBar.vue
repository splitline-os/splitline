<script setup lang="ts">
import { computed } from 'vue';

export interface StackedBarSegment {
    key: string;
    label: string;
    pct: number;
    barClass: string;
    dotClass?: string;
    textClass?: string;
    detail?: string | null;
    title?: string;
}

const props = withDefaults(
    defineProps<{
        segments: StackedBarSegment[];
        heightClass?: string;
        trackClass?: string;
        showLegend?: boolean;
        showDots?: boolean;
        legendClass?: string;
        ariaLabel?: string;
    }>(),
    {
        heightClass: 'h-2.5',
        trackClass: 'bg-zinc-200/80 dark:bg-zinc-800',
        showLegend: true,
        showDots: true,
        legendClass:
            'mt-2 flex flex-wrap items-center justify-between gap-2 font-mono text-[10px] tabular-nums',
        ariaLabel: undefined,
    },
);

function clampPct(pct: number): number {
    return Number.isFinite(pct) ? Math.min(100, Math.max(0, pct)) : 0;
}

const sanitizedSegments = computed<StackedBarSegment[]>(() =>
    props.segments.map((seg) => ({
        ...seg,
        pct: clampPct(seg.pct),
    })),
);
</script>

<template>
    <div>
        <div
            :class="[
                'flex w-full overflow-hidden rounded-full',
                heightClass,
                trackClass,
            ]"
            :role="ariaLabel ? 'img' : undefined"
            :aria-label="ariaLabel"
        >
            <div
                v-for="seg in sanitizedSegments"
                :key="seg.key"
                v-show="seg.pct > 0"
                class="h-full transition-all"
                :class="seg.barClass"
                :style="{ width: `${seg.pct}%` }"
                :title="seg.title ?? `${seg.label} ${seg.pct.toFixed(1)}%`"
            />
        </div>
        <div v-if="showLegend" :class="legendClass">
            <span
                v-for="seg in sanitizedSegments"
                :key="seg.key"
                class="inline-flex items-center gap-1.5"
                :class="seg.textClass ?? 'text-zinc-600 dark:text-zinc-300'"
            >
                <span
                    v-if="showDots && seg.dotClass"
                    class="size-2 rounded-full"
                    :class="seg.dotClass"
                />
                <span>{{ seg.label }} {{ Math.round(seg.pct) }}%</span>
                <span
                    v-if="seg.detail"
                    class="text-zinc-400 dark:text-zinc-500"
                >
                    ({{ seg.detail }})
                </span>
            </span>
        </div>
    </div>
</template>
