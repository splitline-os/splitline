<script lang="ts">
export {
    hasVisibleSensorInsights,
    resolveHrComparisonAudit,
} from '@/components/activities/sensor-insights/visibility';
</script>

<script setup lang="ts">
import { Crosshair } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ConnectedDevicesSection from '@/components/activities/sensor-insights/ConnectedDevicesSection.vue';
import CyclingMechanicsSection from '@/components/activities/sensor-insights/CyclingMechanicsSection.vue';
import MtbAndSurfaceSection from '@/components/activities/sensor-insights/MtbAndSurfaceSection.vue';
import RunningBiomechanicsSection from '@/components/activities/sensor-insights/RunningBiomechanicsSection.vue';
import TerrainAndPhysiologySection, {
    type RecoveryHrEventItem,
} from '@/components/activities/sensor-insights/TerrainAndPhysiologySection.vue';
import {
    detectVisibleSensorSections,
    resolveHrComparisonAudit,
} from '@/components/activities/sensor-insights/visibility';
import { isFiniteNumber } from '@/lib/units';
import type {
    ActivityDetail,
    ActivityDeviceItem,
    ActivityEventItem,
    HighlightRange,
    SensorAnalyticsPayload,
    StreamPoint,
} from '@/types/activity';

const props = withDefaults(
    defineProps<{
        activity: ActivityDetail;
        sensorAnalytics?: SensorAnalyticsPayload | null;
        devices?: ActivityDeviceItem[];
        events?: ActivityEventItem[];
        series?: StreamPoint[];
        usesPace: boolean;
        isRunning: boolean;
        highlightedRange?: HighlightRange | null;
    }>(),
    {
        sensorAnalytics: null,
        devices: () => [],
        events: () => [],
        series: () => [],
        highlightedRange: undefined,
    },
);

const emit = defineEmits<{
    selectRange: [range: HighlightRange | null];
    selectBrakingHotspot: [range: HighlightRange | null];
    focusPoint: [index: number | null];
}>();

const selectedHotspotIndex = ref<number | null>(null);
const lastEmittedLabel = ref<string | null>(null);

watch(
    () => [props.activity.id, props.series.length],
    () => {
        selectedHotspotIndex.value = null;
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
            selectedHotspotIndex.value = null;
            lastEmittedLabel.value = null;
        }
    },
);

const visible = computed(() =>
    detectVisibleSensorSections({
        activity: props.activity,
        sensorAnalytics: props.sensorAnalytics,
        devices: props.devices,
        events: props.events,
    }),
);

const hrAudit = computed(() => resolveHrComparisonAudit(props.sensorAnalytics));

const recoveryHrEvents = computed<RecoveryHrEventItem[]>(() => {
    const fromAnalytics =
        props.sensorAnalytics?.sensor_quality?.recovery_hr_events ?? [];

    if (fromAnalytics.length > 0) {
        return fromAnalytics;
    }

    return props.events
        .filter((ev) => ev.type === 'recovery_hr' && isFiniteNumber(ev.hr))
        .map((ev) => ({
            time: ev.time,
            hr: ev.hr as number,
            drop_from_stop: isFiniteNumber(ev.value) ? ev.value : null,
        }));
});

function handleHotspotSelect(payload: {
    index: number | null;
    range: HighlightRange | null;
    focusIndex: number | null;
}): void {
    selectedHotspotIndex.value = payload.index;
    lastEmittedLabel.value = payload.range?.label ?? null;
    emit('selectBrakingHotspot', payload.range);
    emit('focusPoint', payload.focusIndex);
}

function clearHotspotSelection(): void {
    selectedHotspotIndex.value = null;
    lastEmittedLabel.value = null;
    emit('selectRange', null);
    emit('focusPoint', null);
}
</script>

<template>
    <section
        v-if="visible.any"
        class="rounded-xl border border-zinc-200/90 bg-white p-4 sm:p-5 dark:border-zinc-800/90 dark:bg-[#141417]"
    >
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="size-1.5 rounded-full bg-indigo-500" />
                <h2
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Sensor Insights
                </h2>
            </div>

            <button
                v-if="selectedHotspotIndex !== null"
                type="button"
                class="inline-flex cursor-pointer items-center gap-1 rounded border border-indigo-500/35 bg-indigo-50 px-2 py-0.5 font-mono text-[10px] font-medium text-indigo-700 transition-colors hover:bg-indigo-100 dark:border-indigo-500/30 dark:bg-indigo-500/15 dark:text-indigo-300 dark:hover:bg-indigo-500/25"
                @click="clearHotspotSelection"
            >
                <Crosshair class="size-3" />
                <span>Clear Focus</span>
            </button>
        </div>

        <div class="space-y-6">
            <CyclingMechanicsSection
                v-if="visible.cycling && sensorAnalytics?.cycling"
                :cycling="sensorAnalytics.cycling"
            />

            <RunningBiomechanicsSection
                v-if="visible.running && sensorAnalytics?.running"
                :running="sensorAnalytics.running"
            />

            <MtbAndSurfaceSection
                v-if="visible.mtbOrSurface"
                :mtb="sensorAnalytics?.mtb"
                :surface="sensorAnalytics?.surface"
                :series="series"
                :uses-pace="usesPace"
                :selected-hotspot-index="selectedHotspotIndex"
                @select-hotspot="handleHotspotSelect"
            />

            <TerrainAndPhysiologySection
                v-if="visible.terrain || visible.physiology"
                :terrain-split="sensorAnalytics?.climb_descent_split"
                :physiology="sensorAnalytics?.physiology"
                :recovery-time-hours="activity.recovery_time_hours"
                :recovery-hr-events="recoveryHrEvents"
                :uses-pace="usesPace"
            />

            <ConnectedDevicesSection
                v-if="visible.sensorQuality"
                :hr-audit="hrAudit"
                :devices="devices"
            />
        </div>
    </section>
</template>
