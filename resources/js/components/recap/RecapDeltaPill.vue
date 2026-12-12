<script setup lang="ts">
import { ArrowDownRight, ArrowUpRight } from '@lucide/vue';
import { computed } from 'vue';
import { formatDeltaPct } from '@/lib/recap';

const props = withDefaults(
    defineProps<{
        pct: number;
        compact?: boolean;
        title?: string;
    }>(),
    {
        compact: false,
        title: undefined,
    },
);

const toneClass = computed<string>(() =>
    props.pct >= 0
        ? 'border-emerald-500/25 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'
        : 'border-rose-500/25 bg-rose-500/12 text-rose-700 dark:text-rose-300',
);
</script>

<template>
    <span
        :title="title"
        :class="[
            'inline-flex items-center gap-0.5 rounded-full border font-mono text-[10px] font-semibold tabular-nums',
            compact ? 'px-1.5 py-0.5' : 'px-2 py-0.5',
            toneClass,
        ]"
    >
        <ArrowUpRight
            v-if="pct >= 0"
            :class="compact ? 'size-2.5' : 'size-3'"
        />
        <ArrowDownRight v-else :class="compact ? 'size-2.5' : 'size-3'" />
        {{ formatDeltaPct(pct) }}
    </span>
</template>
