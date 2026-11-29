<script setup lang="ts">
import type { WorkoutTimelineItem } from '@/components/activities/workout/workoutFormatting';

defineProps<{
    items: WorkoutTimelineItem[];
    legend: Array<{ key: string; label: string; dotClass: string }>;
    selectedRowKey: string | null;
    canHighlightMap: boolean;
}>();

const emit = defineEmits<{
    selectStep: [stepNumber: number];
}>();
</script>

<template>
    <div v-if="items.length > 1" class="space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span
                class="font-mono text-[10px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
            >
                Workout Structure Timeline
            </span>
            <span
                v-if="canHighlightMap"
                class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
            >
                Click any step to highlight on route map
            </span>
        </div>

        <div
            class="flex h-9 w-full items-stretch gap-1 overflow-x-auto rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/80 p-1 dark:border-zinc-800/70 dark:bg-zinc-900/50"
        >
            <button
                v-for="item in items"
                :key="`timeline-${item.stepNumber}`"
                type="button"
                :title="item.tooltip"
                :aria-pressed="selectedRowKey === item.rowKey"
                class="relative flex min-w-3 cursor-pointer items-center justify-center overflow-hidden rounded px-1 font-mono text-[10px] font-semibold text-white transition-all"
                :class="[
                    item.barClass,
                    selectedRowKey === item.rowKey
                        ? 'ring-2 ring-zinc-900 ring-offset-1 ring-offset-white dark:ring-white dark:ring-offset-zinc-900'
                        : selectedRowKey !== null
                          ? 'opacity-55 hover:opacity-90'
                          : '',
                ]"
                :style="{
                    flexGrow: Math.max(item.durationSeconds, 1),
                    flexBasis: '0%',
                }"
                @click="emit('selectStep', item.stepNumber)"
            >
                <span
                    v-if="item.showDurationLabel"
                    class="truncate drop-shadow-xs"
                >
                    {{ item.durationText }}
                </span>
            </button>
        </div>

        <div
            class="flex flex-wrap items-center gap-x-3.5 gap-y-1 font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
        >
            <span
                v-for="entry in legend"
                :key="entry.key"
                class="inline-flex items-center gap-1.5"
            >
                <span class="size-2 rounded-xs" :class="entry.dotClass" />
                <span>{{ entry.label }}</span>
            </span>
        </div>
    </div>
</template>
