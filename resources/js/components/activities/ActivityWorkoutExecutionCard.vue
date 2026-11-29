<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import WorkoutStepTable from '@/components/activities/workout/WorkoutStepTable.vue';
import WorkoutStepTimeline from '@/components/activities/workout/WorkoutStepTimeline.vue';
import WorkoutSummaryHeader from '@/components/activities/workout/WorkoutSummaryHeader.vue';
import {
    buildPlannedStepRows,
    buildWorkoutStepRows,
    buildWorkoutTimelineItems,
    deriveWorkoutSummary,
    formatWorkoutTargetRange,
} from '@/components/activities/workout/workoutFormatting';
import { intensityStyle, resolveRangeFromTimes } from '@/lib/telemetry';
import { isFiniteNumber, useUnits } from '@/lib/units';
import type {
    ActivityDetail,
    HighlightRange,
    StreamPoint,
    WorkoutExecutionPayload,
    WorkoutExecutionStep,
} from '@/types/activity';

const props = withDefaults(
    defineProps<{
        activity: ActivityDetail;
        workoutExecution?: WorkoutExecutionPayload | null;
        series?: StreamPoint[];
        usesPace: boolean;
        isRunning: boolean;
        highlightedRange?: HighlightRange | null;
    }>(),
    {
        workoutExecution: null,
        series: () => [],
        highlightedRange: undefined,
    },
);

const emit = defineEmits<{
    selectRange: [range: HighlightRange | null];
}>();

const { units } = useUnits();

const selectedRowKey = ref<string | null>(null);
const lastEmittedLabel = ref<string | null>(null);

watch(
    () => [props.activity.id, props.series.length],
    () => {
        selectedRowKey.value = null;
        lastEmittedLabel.value = null;
    },
);

watch(
    () => props.highlightedRange,
    (nextRange) => {
        if (
            nextRange === null ||
            (nextRange !== undefined &&
                lastEmittedLabel.value !== null &&
                nextRange.label !== lastEmittedLabel.value)
        ) {
            selectedRowKey.value = null;
            lastEmittedLabel.value = null;
        }
    },
);

const steps = computed<WorkoutExecutionStep[]>(
    () => props.workoutExecution?.steps ?? [],
);

const summary = computed(() =>
    deriveWorkoutSummary(props.activity, props.workoutExecution),
);

const formatOptions = computed(() => ({
    usesPace: props.usesPace,
    isRunning: props.isRunning,
    units: units.value,
}));

const stepRows = computed(() =>
    buildWorkoutStepRows(steps.value, formatOptions.value),
);

const plannedStepRows = computed(() =>
    buildPlannedStepRows(
        props.activity.workout_meta?.steps ?? [],
        formatOptions.value,
    ),
);

const timelineData = computed(() =>
    buildWorkoutTimelineItems(steps.value, stepRows.value),
);

const fallbackHrZoneText = computed<string | null>(() => {
    const lo = props.activity.workout_meta?.target_hr_low;
    const hi = props.activity.workout_meta?.target_hr_high;

    return isFiniteNumber(lo) || isFiniteNumber(hi)
        ? formatWorkoutTargetRange('heart_rate', lo, hi, formatOptions.value)
        : null;
});

const stepsHavePower = computed<boolean>(
    () =>
        summary.value.primaryTargetType !== 'power' &&
        steps.value.some(
            (s) => isFiniteNumber(s.actual_avg_power) && s.actual_avg_power > 0,
        ),
);

const stepsHaveFormOrHrr = computed<boolean>(() =>
    stepRows.value.some((row) => row.formText !== null || row.hrr !== null),
);

const canHighlightMap = computed<boolean>(() =>
    props.series.some((pt) => pt.distance !== null && pt.distance > 0),
);

function handleSelectStep(stepNumber: number): void {
    const step = steps.value.find((s) => s.step_number === stepNumber);

    if (!step) {
        return;
    }

    const key = `step-${step.step_number}`;

    if (selectedRowKey.value === key) {
        clearSelection();

        return;
    }

    const phase = intensityStyle(step.intensity).label;
    const label = `Step #${step.step_number} · ${phase}`;
    const range = resolveRangeFromTimes(
        props.series,
        step.start_time,
        step.end_time,
        label,
    );

    if (!range) {
        return;
    }

    selectedRowKey.value = key;
    lastEmittedLabel.value = label;
    emit('selectRange', range);
}

function clearSelection(): void {
    selectedRowKey.value = null;
    lastEmittedLabel.value = null;
    emit('selectRange', null);
}
</script>

<template>
    <section
        class="rounded-xl border border-zinc-200/90 bg-white p-4 sm:p-5 dark:border-zinc-800/90 dark:bg-[#141417]"
    >
        <WorkoutSummaryHeader
            :workout-name="summary.workoutName"
            :description="summary.description"
            :planned-duration-seconds="summary.plannedDurationSeconds"
            :actual-duration-seconds="summary.actualDurationSeconds"
            :step-count="steps.length"
            :has-selection="selectedRowKey !== null"
            :speed-alert-count="summary.speedAlertCount"
            :has-overall-compliance="summary.hasOverallCompliance"
            :overall-compliance="summary.overallCompliance"
            :compliance-labels="summary.complianceLabels"
            @clear-selection="clearSelection"
        />

        <div class="mt-5 space-y-5">
            <WorkoutStepTimeline
                :items="timelineData.items"
                :legend="timelineData.legend"
                :selected-row-key="selectedRowKey"
                :can-highlight-map="canHighlightMap"
                @select-step="handleSelectStep"
            />

            <WorkoutStepTable
                :rows="stepRows"
                :planned-rows="plannedStepRows"
                :fallback-hr-zone-text="fallbackHrZoneText"
                :is-primary-hr-targeted="
                    summary.primaryTargetType === 'heart_rate'
                "
                :uses-pace="usesPace"
                :steps-have-power="stepsHavePower"
                :steps-have-form-or-hrr="stepsHaveFormOrHrr"
                :selected-row-key="selectedRowKey"
                :can-highlight-map="canHighlightMap"
                @select-step="handleSelectStep"
            />
        </div>
    </section>
</template>
