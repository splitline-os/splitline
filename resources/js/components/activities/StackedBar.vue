<script setup lang="ts">
export interface StackedBarSegment {
    key: string;
    label: string;
    pct: number;
    barClass: string;
    dotClass: string;
    textClass?: string;
    detail?: string | null;
}

defineProps<{
    segments: StackedBarSegment[];
}>();
</script>

<template>
    <div>
        <div
            class="flex h-2.5 w-full overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
        >
            <div
                v-for="seg in segments"
                :key="seg.key"
                v-show="seg.pct > 0"
                class="h-full transition-all"
                :class="seg.barClass"
                :style="{ width: `${seg.pct}%` }"
                :title="`${seg.label} ${seg.pct.toFixed(1)}%`"
            />
        </div>
        <div
            class="mt-2 flex flex-wrap items-center justify-between gap-2 font-mono text-[10px] tabular-nums"
        >
            <span
                v-for="seg in segments"
                :key="seg.key"
                class="inline-flex items-center gap-1.5"
                :class="seg.textClass ?? 'text-zinc-600 dark:text-zinc-300'"
            >
                <span class="size-2 rounded-full" :class="seg.dotClass" />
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
