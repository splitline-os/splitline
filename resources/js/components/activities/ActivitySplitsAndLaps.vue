<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import IntervalsTable from '@/components/activities/splits/IntervalsTable.vue';
import LapsTable from '@/components/activities/splits/LapsTable.vue';
import SplitsTable from '@/components/activities/splits/SplitsTable.vue';
import TrailAndSurfaceTab from '@/components/activities/splits/TrailAndSurfaceTab.vue';
import { resolveRangeFromTimes } from '@/lib/telemetry';
import { computeSplitsFromSeries, useUnits } from '@/lib/units';
import type {
    HighlightRange,
    KmSplitItem,
    LapItem,
    SplitItem,
    StreamPoint,
    SurfaceSegmentItem,
    TrailSectionItem,
    WorkoutIntervalItem,
} from '@/types/activity';

type SplitsTabKey = 'splits' | 'laps' | 'intervals' | 'trail';

const props = withDefaults(
    defineProps<{
        series: StreamPoint[];
        kmSplits: KmSplitItem[];
        laps: LapItem[];
        workoutIntervals?: WorkoutIntervalItem[];
        surfaceSegments?: SurfaceSegmentItem[];
        trailSections?: TrailSectionItem[];
        usesPace: boolean;
        isRunning: boolean;
        isSwimming?: boolean;
        accentHex: string;
        cadenceUnit: string;
        highlightedRange?: HighlightRange | null;
    }>(),
    {
        workoutIntervals: () => [],
        surfaceSegments: () => [],
        trailSections: () => [],
        isSwimming: false,
        highlightedRange: undefined,
    },
);

const emit = defineEmits<{
    selectRange: [range: HighlightRange | null];
}>();

const { units, isImperial } = useUnits();

const splitsTab = defineModel<SplitsTabKey>('splitsTab', {
    default: 'splits',
});

const selectedRowKey = ref<string | null>(null);
const lastEmittedLabel = ref<string | null>(null);

watch(
    () => props.series,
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

const splits = computed<SplitItem[]>(() =>
    computeSplitsFromSeries(props.series, props.kmSplits, units.value),
);

const hasTrailOrSurface = computed<boolean>(
    () => props.trailSections.length > 0 || props.surfaceSegments.length > 0,
);

const availableTabs = computed<SplitsTabKey[]>(() => {
    const tabs: SplitsTabKey[] = [];

    if (splits.value.length > 0) {
        tabs.push('splits');
    }

    if (props.laps.length > 0) {
        tabs.push('laps');
    }

    if (props.workoutIntervals.length > 0) {
        tabs.push('intervals');
    }

    if (hasTrailOrSurface.value) {
        tabs.push('trail');
    }

    return tabs;
});

const activeSplitsTab = computed<SplitsTabKey>(() => {
    if (availableTabs.value.includes(splitsTab.value)) {
        return splitsTab.value;
    }

    return availableTabs.value[0] ?? 'splits';
});

const cardHeading = computed<string>(() => {
    const tabs = availableTabs.value;

    if (tabs.length === 0) {
        return 'Splits & Laps';
    }

    if (tabs.length === 1) {
        const singleLabels: Record<SplitsTabKey, string> = {
            splits: 'Splits',
            laps: 'Laps',
            intervals: 'Workout Intervals',
            trail: 'Trail & Surface',
        };

        return singleLabels[tabs[0]];
    }

    const multiLabels: Record<SplitsTabKey, string> = {
        splits: 'Splits',
        laps: 'Laps',
        intervals: 'Intervals',
        trail: 'Trail',
    };
    const labels = tabs.map((tab) => multiLabels[tab]);

    if (labels.length === 2) {
        return `${labels[0]} & ${labels[1]}`;
    }

    return `${labels.slice(0, -1).join(', ')} & ${labels[labels.length - 1]}`;
});

const splitsAreKm = computed<boolean>(
    () =>
        !isImperial.value ||
        (splits.value.length > 0 && splits.value[0].label.startsWith('Km')),
);

function handleToggleRangeRow(payload: {
    rowKey: string;
    startTime: number;
    endTime: number;
    label: string;
}): void {
    if (selectedRowKey.value === payload.rowKey) {
        selectedRowKey.value = null;
        lastEmittedLabel.value = null;
        emit('selectRange', null);

        return;
    }

    const range = resolveRangeFromTimes(
        props.series,
        payload.startTime,
        payload.endTime,
        payload.label,
    );

    if (!range) {
        return;
    }

    selectedRowKey.value = payload.rowKey;
    lastEmittedLabel.value = payload.label;
    emit('selectRange', range);
}
</script>

<template>
    <section
        v-if="availableTabs.length > 0"
        class="overflow-hidden rounded-xl border border-zinc-200/90 bg-white dark:border-zinc-800/90 dark:bg-[#141417]"
    >
        <div
            class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 px-4 py-3 sm:px-5 dark:border-zinc-800/80"
        >
            <span
                class="font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
            >
                {{ cardHeading }}
            </span>

            <div
                v-if="availableTabs.length > 1"
                class="inline-flex flex-wrap rounded-lg border border-zinc-200/90 bg-[#f7f7f5] p-0.5 dark:border-zinc-800 dark:bg-zinc-900/60"
            >
                <button
                    v-if="splits.length > 0"
                    type="button"
                    class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors"
                    :class="
                        activeSplitsTab === 'splits'
                            ? 'bg-white text-zinc-950 dark:bg-zinc-800 dark:text-zinc-100'
                            : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                    "
                    @click="splitsTab = 'splits'"
                >
                    {{ splitsAreKm ? '1 km Splits' : '1 mi Splits' }} ({{
                        splits.length
                    }})
                </button>
                <button
                    v-if="laps.length > 0"
                    type="button"
                    class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors"
                    :class="
                        activeSplitsTab === 'laps'
                            ? 'bg-white text-zinc-950 dark:bg-zinc-800 dark:text-zinc-100'
                            : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                    "
                    @click="splitsTab = 'laps'"
                >
                    Laps ({{ laps.length }})
                </button>
                <button
                    v-if="workoutIntervals.length > 0"
                    type="button"
                    class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors"
                    :class="
                        activeSplitsTab === 'intervals'
                            ? 'bg-white text-zinc-950 dark:bg-zinc-800 dark:text-zinc-100'
                            : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                    "
                    @click="splitsTab = 'intervals'"
                >
                    Intervals ({{ workoutIntervals.length }})
                </button>
                <button
                    v-if="hasTrailOrSurface"
                    type="button"
                    class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors"
                    :class="
                        activeSplitsTab === 'trail'
                            ? 'bg-white text-zinc-950 dark:bg-zinc-800 dark:text-zinc-100'
                            : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                    "
                    @click="splitsTab = 'trail'"
                >
                    Trail &amp; Surface
                    <template v-if="trailSections.length > 0">
                        ({{ trailSections.length }})
                    </template>
                </button>
            </div>
        </div>

        <SplitsTable
            v-if="activeSplitsTab === 'splits' && splits.length > 0"
            :splits="splits"
            :splits-are-km="splitsAreKm"
            :uses-pace="usesPace"
            :is-running="isRunning"
            :is-swimming="isSwimming"
            :accent-hex="accentHex"
            :cadence-unit="cadenceUnit"
        />

        <LapsTable
            v-else-if="activeSplitsTab === 'laps' && laps.length > 0"
            :laps="laps"
            :uses-pace="usesPace"
            :is-running="isRunning"
            :is-swimming="isSwimming"
            :cadence-unit="cadenceUnit"
        />

        <IntervalsTable
            v-else-if="
                activeSplitsTab === 'intervals' && workoutIntervals.length > 0
            "
            :intervals="workoutIntervals"
            :uses-pace="usesPace"
            :is-running="isRunning"
            :is-swimming="isSwimming"
            :selected-row-key="selectedRowKey"
            @toggle-row="handleToggleRangeRow"
        />

        <TrailAndSurfaceTab
            v-else-if="activeSplitsTab === 'trail' && hasTrailOrSurface"
            :trail-sections="trailSections"
            :surface-segments="surfaceSegments"
            :uses-pace="usesPace"
            :is-swimming="isSwimming"
            :selected-row-key="selectedRowKey"
            @toggle-row="handleToggleRangeRow"
        />
    </section>
</template>
