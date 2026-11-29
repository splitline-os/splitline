<script setup lang="ts">
import { AlertTriangle, Clock, Crosshair, Target } from '@lucide/vue';
import { computed } from 'vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import {
    formatComplianceTone,
    formatDurationClock,
    formatNumber,
} from '@/lib/format';
import { isFiniteNumber } from '@/lib/units';

export interface OverallComplianceSummary {
    inTarget: number;
    below: number;
    above: number;
    inSeconds: number | null;
    targetedSeconds: number | null;
}

const props = defineProps<{
    workoutName: string;
    description: string | null;
    plannedDurationSeconds: number | null;
    actualDurationSeconds: number | null;
    stepCount: number;
    hasSelection: boolean;
    speedAlertCount: number | null;
    hasOverallCompliance: boolean;
    overallCompliance: OverallComplianceSummary;
    complianceLabels: {
        below: string;
        inTarget: string;
        above: string;
    };
}>();

const emit = defineEmits<{
    clearSelection: [];
}>();

const complianceTone = computed(() =>
    formatComplianceTone(props.overallCompliance.inTarget),
);

const complianceSegments = computed<StackedBarSegment[]>(() => {
    const { below, inTarget, above } = props.overallCompliance;
    const total = below + inTarget + above;
    const scale = total > 100 ? 100 / total : 1;

    return [
        {
            key: 'below',
            label: props.complianceLabels.below,
            pct: below * scale,
            barClass: 'bg-sky-500',
            dotClass: 'bg-sky-500',
            textClass: 'text-sky-700 dark:text-sky-400',
        },
        {
            key: 'in_target',
            label: props.complianceLabels.inTarget,
            pct: inTarget * scale,
            barClass: 'bg-emerald-500',
            dotClass: 'bg-emerald-500',
            textClass: 'text-emerald-700 dark:text-emerald-400',
        },
        {
            key: 'above',
            label: props.complianceLabels.above,
            pct: above * scale,
            barClass: 'bg-rose-500',
            dotClass: 'bg-rose-500',
            textClass: 'text-rose-700 dark:text-rose-400',
        },
    ];
});
</script>

<template>
    <div class="space-y-4">
        <div
            class="flex flex-col gap-4 border-b border-zinc-200/80 pb-4 lg:flex-row lg:items-start lg:justify-between dark:border-zinc-800/80"
        >
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="size-1.5 rounded-full bg-emerald-500" />
                    <h2
                        class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Workout Execution
                    </h2>
                    <button
                        v-if="hasSelection"
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-1 rounded border border-indigo-500/35 bg-indigo-50 px-2 py-0.5 font-mono text-[10px] font-medium text-indigo-700 transition-colors hover:bg-indigo-100 dark:border-indigo-500/30 dark:bg-indigo-500/15 dark:text-indigo-300 dark:hover:bg-indigo-500/25"
                        @click="emit('clearSelection')"
                    >
                        <Crosshair class="size-3" />
                        <span>Clear Map Focus</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2.5">
                    <h3
                        class="text-lg font-semibold tracking-tight text-zinc-900 sm:text-xl dark:text-zinc-100"
                    >
                        {{ workoutName }}
                    </h3>
                    <span
                        v-if="description"
                        class="inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 font-mono text-[11px] font-medium text-emerald-700 tabular-nums dark:border-emerald-400/30 dark:bg-emerald-500/15 dark:text-emerald-300"
                    >
                        <Target class="size-3 shrink-0" />
                        <span>{{ description }}</span>
                    </span>
                </div>

                <div
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    <span
                        v-if="isFiniteNumber(plannedDurationSeconds)"
                        class="inline-flex items-center gap-1"
                    >
                        <Clock
                            class="size-3 text-zinc-400 dark:text-zinc-500"
                        />
                        Planned
                        {{ formatDurationClock(plannedDurationSeconds) }}
                    </span>
                    <span v-if="isFiniteNumber(actualDurationSeconds)">
                        <span
                            v-if="isFiniteNumber(plannedDurationSeconds)"
                            class="mr-2 text-zinc-300 dark:text-zinc-700"
                        >
                            ·
                        </span>
                        Actual {{ formatDurationClock(actualDurationSeconds) }}
                    </span>
                    <span v-if="stepCount > 0">
                        <span class="mr-2 text-zinc-300 dark:text-zinc-700">
                            ·
                        </span>
                        {{ stepCount }}
                        {{ stepCount === 1 ? 'step' : 'steps' }}
                    </span>
                </div>
            </div>

            <!-- Right Side KPI Badges (1Hz Time in Target + Pace / Speed Alerts) -->
            <div class="flex flex-wrap items-stretch gap-2.5">
                <div
                    v-if="hasOverallCompliance"
                    class="flex flex-col justify-center rounded-lg border px-3 py-2 font-mono tabular-nums"
                    :class="complianceTone.badgeClass"
                >
                    <span
                        class="text-[10px] tracking-wider uppercase opacity-80"
                    >
                        Time in Target
                    </span>
                    <div class="mt-0.5 flex items-baseline gap-1.5">
                        <span class="text-base font-semibold">
                            {{ formatNumber(overallCompliance.inTarget, 1) }}%
                        </span>
                        <span class="text-[11px] font-medium">
                            {{ complianceTone.rating }}
                        </span>
                        <span
                            v-if="
                                overallCompliance.inSeconds !== null &&
                                overallCompliance.targetedSeconds !== null
                            "
                            class="text-[11px] opacity-85"
                        >
                            ·
                            {{
                                formatDurationClock(overallCompliance.inSeconds)
                            }}
                            /
                            {{
                                formatDurationClock(
                                    overallCompliance.targetedSeconds,
                                )
                            }}
                        </span>
                    </div>
                </div>

                <div
                    v-if="speedAlertCount !== null"
                    class="flex flex-col justify-center rounded-lg border border-amber-500/35 bg-amber-500/10 px-3 py-2 font-mono text-amber-700 tabular-nums dark:border-amber-400/30 dark:bg-amber-500/15 dark:text-amber-300"
                >
                    <span
                        class="inline-flex items-center gap-1 text-[10px] tracking-wider uppercase opacity-80"
                    >
                        <AlertTriangle class="size-2.5" />
                        <span>Pace / Speed Alerts</span>
                    </span>
                    <div class="mt-0.5 text-base font-semibold">
                        {{ speedAlertCount }}
                        <span class="text-[11px] font-normal">
                            {{ speedAlertCount === 1 ? 'alert' : 'alerts' }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Overall 1Hz Target Compliance Bar -->
        <div
            v-if="hasOverallCompliance"
            class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3.5 dark:border-zinc-800/70 dark:bg-zinc-900/40"
        >
            <div
                class="mb-2.5 flex flex-wrap items-center justify-between gap-2"
            >
                <span
                    class="font-mono text-[10px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Overall Target Compliance
                </span>
                <span
                    v-if="
                        overallCompliance.inSeconds !== null &&
                        overallCompliance.targetedSeconds !== null
                    "
                    class="font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    {{ formatDurationClock(overallCompliance.inSeconds) }}
                    of
                    {{ formatDurationClock(overallCompliance.targetedSeconds) }}
                    targeted
                </span>
            </div>

            <StackedBar :segments="complianceSegments" />
        </div>
    </div>
</template>
