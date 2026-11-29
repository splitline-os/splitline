<script setup lang="ts">
import InfoPopover from '@/components/InfoPopover.vue';
import type { MetricGlossaryTopic } from '@/lib/metricGlossary';

withDefaults(
    defineProps<{
        label: string;
        value: string;
        sub?: string | null;
        valueClass?: string;
        infoTopic?: MetricGlossaryTopic;
        compact?: boolean;
    }>(),
    {
        sub: null,
        valueClass: 'text-zinc-900 dark:text-zinc-100',
        infoTopic: undefined,
        compact: false,
    },
);
</script>

<template>
    <div class="font-mono tabular-nums">
        <div
            class="inline-flex items-center gap-1 text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
        >
            <span>{{ label }}</span>
            <InfoPopover v-if="infoTopic" :topic="infoTopic" />
        </div>
        <div
            class="mt-0.5 font-semibold"
            :class="[compact ? 'text-xs' : 'text-sm', valueClass]"
        >
            {{ value }}
        </div>
        <div
            v-if="sub"
            class="mt-0.5 text-[10px] text-zinc-500 dark:text-zinc-400"
        >
            {{ sub }}
        </div>
    </div>
</template>
