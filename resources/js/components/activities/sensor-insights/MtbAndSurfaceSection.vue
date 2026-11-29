<script setup lang="ts">
import { Flame, Layers } from '@lucide/vue';
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import MetricTile from '@/components/activities/MetricTile.vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import { formatDurationClock, formatNumber } from '@/lib/format';
import { findNearestSeriesIndexByTime } from '@/lib/telemetry';
import { isFiniteNumber, useUnits } from '@/lib/units';
import type {
    BrakingHotspotItem,
    HighlightRange,
    SensorAnalyticsPayload,
    StreamPoint,
    SurfaceMixPayload,
} from '@/types/activity';

type MtbAnalytics = NonNullable<SensorAnalyticsPayload['mtb']>;

const CARD_CLASS =
    'rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40';

const props = withDefaults(
    defineProps<{
        mtb?: MtbAnalytics | null;
        surface?: SurfaceMixPayload | null;
        series: StreamPoint[];
        usesPace: boolean;
        selectedHotspotIndex: number | null;
    }>(),
    {
        mtb: null,
        surface: null,
    },
);

const emit = defineEmits<{
    selectHotspot: [
        payload: {
            index: number | null;
            range: HighlightRange | null;
            focusIndex: number | null;
        },
    ];
}>();

const { formatDistance, formatShortLength, formatSpeedOrPace } = useUnits();

const hasJumpPhysics = computed<boolean>(() => {
    const m = props.mtb;

    return Boolean(
        m &&
        ((isFiniteNumber(m.max_jump_distance_meters) &&
            m.max_jump_distance_meters > 0) ||
            (isFiniteNumber(m.max_jump_hang_seconds) &&
                m.max_jump_hang_seconds > 0) ||
            (isFiniteNumber(m.max_jump_height_meters) &&
                m.max_jump_height_meters > 0) ||
            (isFiniteNumber(m.total_air_time_seconds) &&
                m.total_air_time_seconds > 0) ||
            (isFiniteNumber(m.avg_jump_score) && m.avg_jump_score > 0)),
    );
});

const brakingHotspots = computed<BrakingHotspotItem[]>(() =>
    (props.mtb?.braking_hotspots ?? []).slice(0, 6),
);

const hotspotCards = computed(() =>
    brakingHotspots.value.map((hotspot, idx) => {
        const speedBefore =
            hotspot.speed_before_mps ?? hotspot.speed_before ?? null;
        const speedAfter =
            hotspot.speed_after_mps ?? hotspot.speed_after ?? null;

        return {
            idx,
            key: `hotspot-${idx}-${hotspot.time}`,
            hotspot,
            timeText: formatDurationClock(hotspot.time),
            decelText: `${formatNumber(hotspot.decel_mps2, 1)} m/s²`,
            speedText: `${formatSpeedOrPace(speedBefore, props.usesPace)} → ${formatSpeedOrPace(speedAfter, props.usesPace)}`,
            distanceText: isFiniteNumber(hotspot.distance)
                ? formatDistance(hotspot.distance, 2)
                : null,
            flowText: isFiniteNumber(hotspot.flow)
                ? `Flow ${formatNumber(hotspot.flow, 1)}`
                : null,
        };
    }),
);

const hasMtbBlock = computed<boolean>(
    () => hasJumpPhysics.value || brakingHotspots.value.length > 0,
);

const surfaceSegments = computed<StackedBarSegment[]>(() => {
    const s = props.surface;

    if (!s) {
        return [];
    }

    const unpaved = isFiniteNumber(s.unpaved_pct)
        ? Math.max(0, Math.min(100, s.unpaved_pct))
        : 0;
    const paved = isFiniteNumber(s.paved_pct)
        ? Math.max(0, Math.min(100 - unpaved, s.paved_pct))
        : Math.max(0, 100 - unpaved);

    return [
        {
            key: 'unpaved',
            label: 'Unpaved',
            pct: unpaved,
            barClass: 'bg-amber-600',
            dotClass: 'bg-amber-600',
            textClass: 'text-amber-700 dark:text-amber-400',
            detail:
                isFiniteNumber(s.unpaved_distance_meters) &&
                s.unpaved_distance_meters > 0
                    ? formatDistance(s.unpaved_distance_meters, 2)
                    : null,
        },
        {
            key: 'paved',
            label: 'Paved',
            pct: paved,
            barClass: 'bg-blue-500',
            dotClass: 'bg-blue-500',
            textClass: 'text-blue-700 dark:text-blue-400',
            detail:
                isFiniteNumber(s.paved_distance_meters) &&
                s.paved_distance_meters > 0
                    ? formatDistance(s.paved_distance_meters, 2)
                    : null,
        },
    ];
});

function handleHotspotClick(hotspot: BrakingHotspotItem, index: number): void {
    if (props.selectedHotspotIndex === index) {
        emit('selectHotspot', { index: null, range: null, focusIndex: null });

        return;
    }

    const nearestIdx = findNearestSeriesIndexByTime(props.series, hotspot.time);
    const resolvedDistance = isFiniteNumber(hotspot.distance)
        ? hotspot.distance
        : nearestIdx !== null &&
            isFiniteNumber(props.series[nearestIdx]?.distance)
          ? props.series[nearestIdx].distance
          : null;

    const range: HighlightRange | null =
        resolvedDistance !== null
            ? {
                  startDistance: Math.max(0, resolvedDistance - 100),
                  endDistance: resolvedDistance + 100,
                  label: `Braking #${index + 1} · ${formatDistance(resolvedDistance, 2)}`,
              }
            : null;

    emit('selectHotspot', {
        index,
        range,
        focusIndex: nearestIdx,
    });
}
</script>

<template>
    <div class="space-y-6">
        <!-- MTB Jumps & Trail Braking -->
        <div v-if="hasMtbBlock && mtb" class="space-y-3">
            <div class="flex items-center gap-1.5">
                <Flame class="size-3.5 text-amber-600 dark:text-amber-400" />
                <h3
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    MTB Jumps &amp; Trail Braking
                </h3>
            </div>

            <div class="space-y-3">
                <div v-if="hasJumpPhysics" :class="CARD_CLASS">
                    <div
                        class="mb-2.5 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Jump Physics
                    </div>
                    <div
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5"
                    >
                        <MetricTile
                            v-if="
                                isFiniteNumber(mtb.max_jump_distance_meters) &&
                                mtb.max_jump_distance_meters > 0
                            "
                            label="Max Dist"
                            :value="
                                formatShortLength(
                                    mtb.max_jump_distance_meters,
                                    1,
                                )
                            "
                        />
                        <MetricTile
                            v-if="
                                isFiniteNumber(mtb.max_jump_hang_seconds) &&
                                mtb.max_jump_hang_seconds > 0
                            "
                            label="Max Hang"
                            :value="`${formatNumber(mtb.max_jump_hang_seconds, 2)} s`"
                        />
                        <MetricTile
                            v-if="
                                isFiniteNumber(mtb.max_jump_height_meters) &&
                                mtb.max_jump_height_meters > 0
                            "
                            :label="
                                mtb.jump_height_estimated !== false
                                    ? 'Est. Height'
                                    : 'Max Height'
                            "
                            :value="
                                formatShortLength(mtb.max_jump_height_meters, 2)
                            "
                        />
                        <MetricTile
                            v-if="
                                isFiniteNumber(mtb.total_air_time_seconds) &&
                                mtb.total_air_time_seconds > 0
                            "
                            label="Air Time"
                            :value="`${formatNumber(mtb.total_air_time_seconds, 1)} s`"
                        />
                        <MetricTile
                            v-if="
                                isFiniteNumber(mtb.avg_jump_score) &&
                                mtb.avg_jump_score > 0
                            "
                            label="Avg Score"
                            :value="formatNumber(mtb.avg_jump_score, 1)"
                        />
                    </div>
                </div>

                <!-- Trail Braking Hotspots -->
                <div v-if="hotspotCards.length > 0" :class="CARD_CLASS">
                    <div
                        class="mb-2.5 flex flex-wrap items-center justify-between gap-2"
                    >
                        <div class="inline-flex items-center gap-1">
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Trail Braking Hotspots
                            </span>
                            <InfoPopover topic="braking_hotspots" />
                        </div>
                        <span
                            class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                        >
                            Select to focus on map
                        </span>
                    </div>

                    <div
                        class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <button
                            v-for="card in hotspotCards"
                            :key="card.key"
                            type="button"
                            class="flex cursor-pointer flex-col gap-1.5 rounded-md border px-2.5 py-2 text-left font-mono transition-colors"
                            :class="
                                selectedHotspotIndex === card.idx
                                    ? 'border-indigo-500/60 bg-indigo-50/80 dark:border-indigo-400/50 dark:bg-indigo-500/15'
                                    : 'border-zinc-200/80 bg-white/80 hover:border-rose-400/50 hover:bg-rose-50/40 dark:border-zinc-800/80 dark:bg-[#141417]/80 dark:hover:border-rose-500/40 dark:hover:bg-rose-500/10'
                            "
                            @click="handleHotspotClick(card.hotspot, card.idx)"
                        >
                            <div
                                class="flex items-center justify-between gap-2 tabular-nums"
                            >
                                <span
                                    class="text-[10px] font-semibold text-zinc-700 dark:text-zinc-200"
                                >
                                    #{{ card.idx + 1 }} · {{ card.timeText }}
                                </span>
                                <span
                                    class="rounded bg-rose-500/12 px-1.5 py-0.5 text-[10px] font-semibold text-rose-700 dark:bg-rose-500/20 dark:text-rose-300"
                                >
                                    {{ card.decelText }}
                                </span>
                            </div>

                            <div
                                class="flex flex-wrap items-center justify-between gap-1.5 text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                            >
                                <span>{{ card.speedText }}</span>
                                <span v-if="card.distanceText">
                                    {{ card.distanceText }}
                                </span>
                            </div>

                            <div
                                v-if="card.flowText"
                                class="text-[10px] text-amber-700 tabular-nums dark:text-amber-400"
                            >
                                {{ card.flowText }}
                            </div>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Standalone Surface Mix Card -->
        <div v-if="surface && surfaceSegments.length > 0" class="space-y-3">
            <div class="flex items-center gap-1.5">
                <Layers class="size-3.5 text-amber-600 dark:text-amber-400" />
                <h3
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Surface Mix
                </h3>
            </div>

            <div :class="CARD_CLASS">
                <StackedBar :segments="surfaceSegments" />
            </div>
        </div>
    </div>
</template>
