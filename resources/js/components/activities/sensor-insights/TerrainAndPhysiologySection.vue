<script setup lang="ts">
import { HeartPulse, Mountain, Timer } from '@lucide/vue';
import { computed } from 'vue';
import MetricTile from '@/components/activities/MetricTile.vue';
import {
    formatDurationClock,
    formatHrRecovery,
    formatNumber,
    formatRecoveryTime,
} from '@/lib/format';
import { isFiniteNumber, useUnits } from '@/lib/units';
import type {
    GradeBucketSplit,
    SensorAnalyticsPayload,
} from '@/types/activity';

type TerrainSplit = NonNullable<SensorAnalyticsPayload['climb_descent_split']>;
type PhysiologyAnalytics = NonNullable<SensorAnalyticsPayload['physiology']>;

export interface RecoveryHrEventItem {
    time: number;
    hr: number;
    drop_from_stop?: number | null;
}

const CARD_CLASS =
    'rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40';

const props = withDefaults(
    defineProps<{
        terrainSplit?: TerrainSplit | null;
        physiology?: PhysiologyAnalytics | null;
        recoveryTimeHours?: number | null;
        recoveryHrEvents?: RecoveryHrEventItem[];
        usesPace: boolean;
    }>(),
    {
        terrainSplit: null,
        physiology: null,
        recoveryTimeHours: null,
        recoveryHrEvents: () => [],
    },
);

const {
    elevationFromMeters,
    elevationUnit,
    formatDistance,
    formatSpeedOrPace,
} = useUnits();

function formatSignedElevation(meters: number | null | undefined): string {
    if (!isFiniteNumber(meters)) {
        return '—';
    }

    const rounded = Math.round(elevationFromMeters(meters));

    if (rounded === 0) {
        return `0 ${elevationUnit.value}`;
    }

    return `${rounded > 0 ? '+' : '−'}${formatNumber(Math.abs(rounded), 0)} ${elevationUnit.value}`;
}

const hasTerrainSection = computed<boolean>(() => {
    const split = props.terrainSplit;

    if (!split) {
        return false;
    }

    return (
        (split.climb !== null &&
            split.climb !== undefined &&
            split.climb.duration_seconds > 0) ||
        (split.descent !== null &&
            split.descent !== undefined &&
            split.descent.duration_seconds > 0)
    );
});

const terrainBuckets = computed<
    Array<{
        key: 'climb' | 'flat' | 'descent';
        title: string;
        gradeHint: string;
        dotClass: string;
        accentClass: string;
        data: GradeBucketSplit | null;
        timePct: number | null;
    }>
>(() => {
    const split = props.terrainSplit;

    if (!split) {
        return [];
    }

    const totalSec =
        (split.climb?.duration_seconds ?? 0) +
        (split.flat?.duration_seconds ?? 0) +
        (split.descent?.duration_seconds ?? 0);

    const makePct = (bucket: GradeBucketSplit | null | undefined) =>
        totalSec > 0 && bucket && bucket.duration_seconds > 0
            ? (bucket.duration_seconds / totalSec) * 100
            : null;

    return [
        {
            key: 'climb',
            title: 'Climb',
            gradeHint: '≥ +2.5%',
            dotClass: 'bg-amber-500',
            accentClass: 'text-amber-700 dark:text-amber-400',
            data: split.climb ?? null,
            timePct: makePct(split.climb),
        },
        {
            key: 'flat',
            title: 'Flat',
            gradeHint: '−2.5% to +2.5%',
            dotClass: 'bg-sky-500',
            accentClass: 'text-sky-700 dark:text-sky-400',
            data: split.flat ?? null,
            timePct: makePct(split.flat),
        },
        {
            key: 'descent',
            title: 'Descent',
            gradeHint: '≤ −2.5%',
            dotClass: 'bg-emerald-500',
            accentClass: 'text-emerald-700 dark:text-emerald-400',
            data: split.descent ?? null,
            timePct: makePct(split.descent),
        },
    ];
});

const mappedRecoveryEvents = computed(() =>
    props.recoveryHrEvents.map((ev, idx) => ({
        key: `rec-hr-${idx}-${ev.time}`,
        hrText: `${Math.round(ev.hr)} bpm`,
        delta: formatHrRecovery(ev.drop_from_stop, { includeUnit: false }),
        timeText: formatDurationClock(ev.time),
    })),
);

const hasPhysiologySection = computed<boolean>(
    () =>
        (isFiniteNumber(props.recoveryTimeHours) &&
            props.recoveryTimeHours > 0) ||
        isFiniteNumber(props.physiology?.vo2max_precise) ||
        isFiniteNumber(props.physiology?.epoc_load) ||
        isFiniteNumber(props.physiology?.lthr) ||
        mappedRecoveryEvents.value.length > 0,
);
</script>

<template>
    <div class="space-y-6">
        <!-- Terrain Breakdown (Climb / Flat / Descent) -->
        <div v-if="hasTerrainSection" class="space-y-3">
            <div class="flex items-center gap-1.5">
                <Mountain class="size-3.5 text-amber-500" />
                <h3
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Terrain Breakdown (Climb / Flat / Descent)
                </h3>
            </div>

            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <div
                    v-for="bucket in terrainBuckets"
                    :key="bucket.key"
                    :class="CARD_CLASS"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5">
                            <span
                                class="size-2 rounded-full"
                                :class="bucket.dotClass"
                            />
                            <span
                                class="font-mono text-[11px] font-medium tracking-wider text-zinc-700 uppercase dark:text-zinc-200"
                            >
                                {{ bucket.title }}
                            </span>
                            <span
                                class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                            >
                                {{ bucket.gradeHint }}
                            </span>
                        </div>
                        <span
                            v-if="bucket.timePct !== null"
                            class="font-mono text-[10px] font-semibold tabular-nums"
                            :class="bucket.accentClass"
                        >
                            {{ Math.round(bucket.timePct) }}%
                        </span>
                    </div>

                    <template
                        v-if="bucket.data && bucket.data.duration_seconds > 0"
                    >
                        <div
                            class="mt-2.5 flex items-baseline justify-between gap-2 font-mono tabular-nums"
                        >
                            <span
                                class="text-base font-semibold text-zinc-900 dark:text-zinc-100"
                            >
                                {{
                                    formatDurationClock(
                                        bucket.data.duration_seconds,
                                    )
                                }}
                            </span>
                            <span
                                class="text-xs text-zinc-600 dark:text-zinc-300"
                            >
                                {{
                                    formatDistance(
                                        bucket.data.distance_meters,
                                        2,
                                    )
                                }}
                            </span>
                        </div>

                        <div
                            class="mt-2.5 grid grid-cols-2 gap-x-3 gap-y-2 border-t border-zinc-200/70 pt-2 dark:border-zinc-800/70"
                        >
                            <MetricTile
                                :label="usesPace ? 'Pace' : 'Speed'"
                                :value="
                                    formatSpeedOrPace(
                                        bucket.data.avg_speed,
                                        usesPace,
                                    )
                                "
                                compact
                            />
                            <MetricTile
                                v-if="isFiniteNumber(bucket.data.avg_hr)"
                                label="Avg HR"
                                :value="`${Math.round(bucket.data.avg_hr)} bpm`"
                                value-class="text-rose-700 dark:text-rose-400"
                                compact
                            />
                            <MetricTile
                                v-if="isFiniteNumber(bucket.data.avg_power)"
                                label="Avg Power"
                                :value="`${Math.round(bucket.data.avg_power)} W`"
                                value-class="text-violet-700 dark:text-violet-400"
                                compact
                            />
                            <MetricTile
                                v-if="
                                    isFiniteNumber(bucket.data.elevation_change)
                                "
                                label="Elev Δ"
                                :value="
                                    formatSignedElevation(
                                        bucket.data.elevation_change,
                                    )
                                "
                                compact
                            />
                            <MetricTile
                                v-if="
                                    isFiniteNumber(bucket.data.avg_flow) &&
                                    bucket.data.avg_flow > 0
                                "
                                label="Avg Flow"
                                :value="formatNumber(bucket.data.avg_flow, 1)"
                                value-class="text-amber-700 dark:text-amber-400"
                                compact
                            />
                        </div>
                    </template>

                    <div
                        v-else
                        class="mt-3 font-mono text-xs text-zinc-400 dark:text-zinc-500"
                    >
                        No time in bucket
                    </div>
                </div>
            </div>
        </div>

        <!-- Physiology & Recovery -->
        <div v-if="hasPhysiologySection" class="space-y-3">
            <div class="flex items-center gap-1.5">
                <HeartPulse class="size-3.5 text-rose-500" />
                <h3
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Physiology &amp; Recovery
                </h3>
            </div>

            <div :class="CARD_CLASS">
                <div class="mb-2.5 flex items-center justify-between">
                    <span
                        class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Recovery &amp; Physiology
                    </span>
                    <Timer class="size-3.5 text-emerald-500" />
                </div>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <MetricTile
                        v-if="
                            isFiniteNumber(recoveryTimeHours) &&
                            recoveryTimeHours > 0
                        "
                        label="Recovery Time"
                        :value="formatRecoveryTime(recoveryTimeHours)"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(physiology?.vo2max_precise)"
                        label="VO2 Max"
                        :value="formatNumber(physiology.vo2max_precise, 2)"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(physiology?.epoc_load)"
                        label="EPOC Load"
                        :value="formatNumber(physiology.epoc_load, 1)"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(physiology?.lthr)"
                        label="LTHR"
                        :value="`${Math.round(physiology.lthr)} bpm`"
                        value-class="text-rose-700 dark:text-rose-400"
                    />
                </div>

                <div
                    v-if="mappedRecoveryEvents.length > 0"
                    class="mt-3 border-t border-zinc-200/70 pt-2.5 dark:border-zinc-800/70"
                >
                    <div
                        class="mb-1.5 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Recovery HR Events
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="ev in mappedRecoveryEvents"
                            :key="ev.key"
                            class="inline-flex items-center gap-1.5 rounded-md border border-zinc-200/80 bg-white/80 px-2 py-1 font-mono text-[11px] tabular-nums dark:border-zinc-800/80 dark:bg-[#141417]/80"
                        >
                            <span
                                class="font-semibold text-zinc-900 dark:text-zinc-100"
                            >
                                {{ ev.hrText }}
                            </span>
                            <span v-if="ev.delta" :class="ev.delta.colorClass">
                                ({{ ev.delta.text }})
                            </span>
                            <span
                                class="text-[10px] text-zinc-500 dark:text-zinc-400"
                            >
                                @ {{ ev.timeText }}
                            </span>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
