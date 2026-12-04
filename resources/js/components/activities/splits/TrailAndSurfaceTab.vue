<script setup lang="ts">
import { computed } from 'vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import { formatDurationClock, formatNumber } from '@/lib/format';
import { trailDifficultyMeta } from '@/lib/telemetry';
import { isFiniteNumber, useUnits } from '@/lib/units';
import type { SurfaceSegmentItem, TrailSectionItem } from '@/types/activity';

const props = defineProps<{
    trailSections: TrailSectionItem[];
    surfaceSegments: SurfaceSegmentItem[];
    usesPace: boolean;
    isSwimming: boolean;
    selectedRowKey: string | null;
}>();

const emit = defineEmits<{
    toggleRow: [
        payload: {
            rowKey: string;
            startTime: number;
            endTime: number;
            label: string;
        },
    ];
}>();

const {
    elevationUnit,
    vamUnit,
    elevationFromMeters,
    formatDistance,
    formatElevation,
    formatPace,
    formatPace100m,
    formatSpeed,
} = useUnits();

function formatPrimaryPaceOrSpeed(speedMps: number | null): string {
    if (props.isSwimming) {
        return formatPace100m(speedMps);
    }

    return props.usesPace ? formatPace(speedMps) : formatSpeed(speedMps);
}

function formatSignedVam(verticalSpeedMps: number | null | undefined): string {
    if (!isFiniteNumber(verticalSpeedMps)) {
        return '—';
    }

    const rounded = Math.round(elevationFromMeters(verticalSpeedMps * 3600));
    const sign = rounded > 0 ? '+' : '';

    return `${sign}${formatNumber(rounded, 0)} ${vamUnit.value}`;
}

function surfaceBadge(surface: string | null | undefined): {
    label: string;
    classes: string;
} {
    const raw = (surface ?? '').trim();
    const normalized = raw.toLowerCase();

    if (normalized === 'paved') {
        return {
            label: 'Paved',
            classes:
                'bg-blue-500/12 text-blue-700 border-blue-500/25 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-400/30',
        };
    }

    if (normalized === 'unpaved') {
        return {
            label: 'Unpaved',
            classes:
                'bg-amber-500/12 text-amber-700 border-amber-500/25 dark:bg-amber-500/15 dark:text-amber-300 dark:border-amber-400/30',
        };
    }

    return {
        label: raw ? raw.charAt(0).toUpperCase() + raw.slice(1) : 'Unknown',
        classes:
            'bg-zinc-500/10 text-zinc-600 border-zinc-400/25 dark:bg-zinc-700/40 dark:text-zinc-300 dark:border-zinc-600/40',
    };
}

interface SurfaceAggregate {
    key: 'paved' | 'unpaved';
    label: string;
    distanceMeters: number;
    pct: number;
    avgSpeed: number | null;
    elevationGain: number;
    avgHr: number | null;
}

const surfaceSummary = computed<{
    totalDistanceMeters: number;
    paved: SurfaceAggregate;
    unpaved: SurfaceAggregate;
} | null>(() => {
    if (props.surfaceSegments.length === 0) {
        return null;
    }

    const buildBucket = (
        key: 'paved' | 'unpaved',
        label: string,
    ): SurfaceAggregate => {
        let distanceMeters = 0;
        let durationSeconds = 0;
        let speedWeighted = 0;
        let speedDuration = 0;
        let hrWeighted = 0;
        let hrDuration = 0;
        let elevationGain = 0;

        for (const seg of props.surfaceSegments) {
            if ((seg.surface ?? '').toLowerCase() !== key) {
                continue;
            }

            const dur = Math.max(0, seg.duration_seconds);
            distanceMeters += Math.max(0, seg.distance_meters);
            durationSeconds += dur;

            if (isFiniteNumber(seg.avg_speed)) {
                const weight = dur > 0 ? dur : 1;
                speedWeighted += seg.avg_speed * weight;
                speedDuration += weight;
            }

            if (isFiniteNumber(seg.avg_hr)) {
                const weight = dur > 0 ? dur : 1;
                hrWeighted += seg.avg_hr * weight;
                hrDuration += weight;
            }

            if (isFiniteNumber(seg.elevation_gain)) {
                elevationGain += seg.elevation_gain;
            }
        }

        const avgSpeed =
            speedDuration > 0
                ? speedWeighted / speedDuration
                : durationSeconds > 0
                  ? distanceMeters / durationSeconds
                  : null;

        return {
            key,
            label,
            distanceMeters,
            pct: 0,
            avgSpeed,
            elevationGain,
            avgHr: hrDuration > 0 ? hrWeighted / hrDuration : null,
        };
    };

    const paved = buildBucket('paved', 'Paved');
    const unpaved = buildBucket('unpaved', 'Unpaved');
    const totalDistanceMeters = paved.distanceMeters + unpaved.distanceMeters;

    if (totalDistanceMeters > 0) {
        paved.pct = (paved.distanceMeters / totalDistanceMeters) * 100;
        unpaved.pct = (unpaved.distanceMeters / totalDistanceMeters) * 100;
    }

    return { totalDistanceMeters, paved, unpaved };
});

const surfaceBarSegments = computed<StackedBarSegment[]>(() => {
    if (!surfaceSummary.value) {
        return [];
    }

    const { paved, unpaved } = surfaceSummary.value;

    return [
        {
            key: 'paved',
            label: 'Paved',
            pct: paved.pct,
            barClass: 'bg-blue-500',
            dotClass: 'bg-blue-500',
            textClass: 'text-blue-700 dark:text-blue-400',
            detail:
                paved.distanceMeters > 0
                    ? formatDistance(paved.distanceMeters, 2)
                    : null,
        },
        {
            key: 'unpaved',
            label: 'Unpaved',
            pct: unpaved.pct,
            barClass: 'bg-amber-600',
            dotClass: 'bg-amber-600',
            textClass: 'text-amber-700 dark:text-amber-400',
            detail:
                unpaved.distanceMeters > 0
                    ? formatDistance(unpaved.distanceMeters, 2)
                    : null,
        },
    ];
});

const mappedTrailRows = computed(() =>
    props.trailSections.map((section, idx) => {
        const diff = trailDifficultyMeta(section.difficulty_tier);
        const indexNum = section.index || idx + 1;

        return {
            key: `trail-${section.index}-${idx}`,
            rowKey: `trail-${idx}`,
            indexLabel: `#${indexNum}`,
            rangeLabel: `Section #${indexNum} · ${diff.label}`,
            startTime: section.start_time,
            endTime: section.end_time,
            difficultyLabel: diff.label,
            difficultyClass: diff.badgeClass,
            distanceText: formatDistance(section.distance_meters, 2),
            durationText: formatDurationClock(section.duration_seconds),
            paceText: formatPrimaryPaceOrSpeed(section.avg_speed),
            hasVertSpeed: isFiniteNumber(section.vertical_speed_mps),
            vamText: formatSignedVam(section.vertical_speed_mps),
            elevGain: Math.round(
                elevationFromMeters(section.elevation_gain ?? 0),
            ),
            elevLoss: Math.round(
                elevationFromMeters(section.elevation_loss ?? 0),
            ),
            hasFlow: isFiniteNumber(section.avg_flow),
            flowText: isFiniteNumber(section.avg_flow)
                ? section.avg_flow.toFixed(1)
                : '—',
            hrText: isFiniteNumber(section.avg_hr)
                ? `${Math.round(section.avg_hr)} bpm`
                : null,
            hasJumps:
                isFiniteNumber(section.jump_count) && section.jump_count > 0,
            jumpsText:
                isFiniteNumber(section.jump_count) && section.jump_count > 0
                    ? String(section.jump_count)
                    : '—',
        };
    }),
);

const trailColumns = computed(() => ({
    vertSpeed: mappedTrailRows.value.some((r) => r.hasVertSpeed),
    flow: mappedTrailRows.value.some((r) => r.hasFlow),
    jumps: mappedTrailRows.value.some((r) => r.hasJumps),
}));

const mappedSurfaceRows = computed(() =>
    props.surfaceSegments.map((seg, idx) => {
        const badge = surfaceBadge(seg.surface);

        return {
            key: `surface-${idx}`,
            rowKey: `surface-${idx}`,
            indexLabel: `#${idx + 1}`,
            rangeLabel: `${badge.label} #${idx + 1}`,
            startTime: seg.start_time,
            endTime: seg.end_time,
            badgeLabel: badge.label,
            badgeClass: badge.classes,
            distanceText: formatDistance(seg.distance_meters, 2),
            durationText: formatDurationClock(seg.duration_seconds),
            paceText: formatPrimaryPaceOrSpeed(seg.avg_speed),
            elevGain: Math.round(elevationFromMeters(seg.elevation_gain ?? 0)),
            elevLoss: Math.round(elevationFromMeters(seg.elevation_loss ?? 0)),
            hasFlow: isFiniteNumber(seg.avg_flow),
            flowText: isFiniteNumber(seg.avg_flow)
                ? seg.avg_flow.toFixed(1)
                : '—',
            hrText: isFiniteNumber(seg.avg_hr)
                ? `${Math.round(seg.avg_hr)} bpm`
                : null,
        };
    }),
);

const surfaceHaveFlow = computed<boolean>(() =>
    mappedSurfaceRows.value.some((r) => r.hasFlow),
);
</script>

<template>
    <div>
        <!-- Paved vs Unpaved Summary Bar -->
        <div
            v-if="surfaceSummary"
            class="border-b border-zinc-200/80 bg-[#f7f7f5]/50 p-4 sm:px-5 dark:border-zinc-800/80 dark:bg-zinc-900/35"
        >
            <div class="mb-2 flex items-center justify-between gap-2">
                <span
                    class="font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Surface Split (Paved vs Unpaved)
                </span>
                <span
                    class="font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    {{ formatDistance(surfaceSummary.totalDistanceMeters, 2) }}
                    total
                </span>
            </div>

            <StackedBar :segments="surfaceBarSegments" class="mb-3" />

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div
                    v-for="bucket in [
                        surfaceSummary.paved,
                        surfaceSummary.unpaved,
                    ]"
                    :key="bucket.key"
                    class="rounded-lg border border-zinc-200/80 bg-white px-3.5 py-2.5 dark:border-zinc-800/80 dark:bg-[#141417]"
                >
                    <div class="mb-1.5 flex items-center justify-between">
                        <span
                            class="inline-flex items-center gap-1.5 font-mono text-xs font-medium text-zinc-900 dark:text-zinc-100"
                        >
                            <span
                                class="size-2 rounded-full"
                                :class="
                                    bucket.key === 'paved'
                                        ? 'bg-blue-500'
                                        : 'bg-amber-600'
                                "
                            />
                            {{ bucket.label }}
                        </span>
                        <span
                            class="font-mono text-xs font-semibold tabular-nums"
                            :class="
                                bucket.key === 'paved'
                                    ? 'text-blue-600 dark:text-blue-400'
                                    : 'text-amber-600 dark:text-amber-400'
                            "
                        >
                            {{ Math.round(bucket.pct) }}%
                        </span>
                    </div>
                    <div
                        class="flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-[11px] text-zinc-600 tabular-nums dark:text-zinc-400"
                    >
                        <span>{{
                            formatDistance(bucket.distanceMeters, 2)
                        }}</span>
                        <span v-if="bucket.avgSpeed !== null">
                            {{ formatPrimaryPaceOrSpeed(bucket.avgSpeed) }}
                        </span>
                        <span
                            >+{{ formatElevation(bucket.elevationGain) }}</span
                        >
                        <span
                            v-if="bucket.avgHr !== null"
                            class="text-rose-600 dark:text-rose-400"
                        >
                            {{ Math.round(bucket.avgHr) }} bpm
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Trail Difficulty Sections Table -->
        <div v-if="mappedTrailRows.length > 0" class="overflow-x-auto">
            <table class="w-full text-left text-sm tabular-nums">
                <thead
                    class="border-b border-zinc-200/80 bg-[#f7f7f5]/80 font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/50 dark:text-zinc-400"
                >
                    <tr>
                        <th class="px-4 py-2.5 font-medium whitespace-nowrap">
                            Section
                        </th>
                        <th class="px-4 py-2.5 font-medium whitespace-nowrap">
                            Difficulty
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Distance
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Duration
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            {{ usesPace ? 'Pace' : 'Speed' }}
                        </th>
                        <th
                            v-if="trailColumns.vertSpeed"
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            VAM
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Elev +/-
                        </th>
                        <th
                            v-if="trailColumns.flow"
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Avg Flow
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Avg HR
                        </th>
                        <th
                            v-if="trailColumns.jumps"
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Jumps
                        </th>
                    </tr>
                </thead>

                <tbody
                    class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
                >
                    <tr
                        v-for="row in mappedTrailRows"
                        :key="row.key"
                        tabindex="0"
                        :aria-current="
                            selectedRowKey === row.rowKey ? 'true' : undefined
                        "
                        :data-selected="
                            selectedRowKey === row.rowKey ? 'true' : undefined
                        "
                        class="cursor-pointer transition-colors focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-zinc-500 focus-visible:[&>td]:ring-1 focus-visible:[&>td]:ring-zinc-500 focus-visible:[&>td]:ring-inset"
                        :class="
                            selectedRowKey === row.rowKey
                                ? 'bg-orange-500/10 dark:bg-orange-500/15'
                                : 'hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40'
                        "
                        title="Click to highlight on map and charts"
                        @click="
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                        @keydown.enter.self.prevent="
                            !$event.repeat &&
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                        @keydown.space.self.prevent="
                            !$event.repeat &&
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                    >
                        <td
                            class="px-4 py-2.5 font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.indexLabel }}
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            <span
                                class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                :class="row.difficultyClass"
                            >
                                {{ row.difficultyLabel }}
                            </span>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.distanceText }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                        >
                            {{ row.durationText }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.paceText }}
                        </td>
                        <td
                            v-if="trailColumns.vertSpeed"
                            class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-600 dark:text-zinc-400"
                        >
                            {{ row.vamText }}
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <span
                                class="text-emerald-600 dark:text-emerald-400"
                            >
                                +{{ row.elevGain }}
                            </span>
                            <span class="text-zinc-400"> / </span>
                            <span class="text-zinc-500 dark:text-zinc-400">
                                -{{ row.elevLoss }} {{ elevationUnit }}
                            </span>
                        </td>
                        <td
                            v-if="trailColumns.flow"
                            class="px-4 py-2.5 text-right whitespace-nowrap text-teal-600 dark:text-teal-400"
                        >
                            {{ row.flowText }}
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <span
                                v-if="row.hrText"
                                class="text-rose-600 dark:text-rose-400"
                            >
                                {{ row.hrText }}
                            </span>
                            <span
                                v-else
                                class="text-zinc-400 dark:text-zinc-500"
                            >
                                —
                            </span>
                        </td>
                        <td
                            v-if="trailColumns.jumps"
                            class="px-4 py-2.5 text-right whitespace-nowrap text-indigo-600 dark:text-indigo-400"
                        >
                            {{ row.jumpsText }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Surface Segments Table -->
        <div
            v-if="mappedSurfaceRows.length > 0"
            class="overflow-x-auto"
            :class="
                mappedTrailRows.length > 0
                    ? 'border-t border-zinc-200/80 dark:border-zinc-800/80'
                    : ''
            "
        >
            <div
                v-if="mappedTrailRows.length > 0"
                class="border-b border-zinc-200/70 bg-[#f7f7f5]/50 px-4 py-2 font-mono text-[10px] tracking-wider text-zinc-500 uppercase sm:px-5 dark:border-zinc-800/70 dark:bg-zinc-900/30 dark:text-zinc-400"
            >
                Surface Segments ({{ mappedSurfaceRows.length }})
            </div>
            <table class="w-full text-left text-sm tabular-nums">
                <thead
                    class="border-b border-zinc-200/80 bg-[#f7f7f5]/80 font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/50 dark:text-zinc-400"
                >
                    <tr>
                        <th class="px-4 py-2.5 font-medium whitespace-nowrap">
                            Segment
                        </th>
                        <th class="px-4 py-2.5 font-medium whitespace-nowrap">
                            Surface
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Distance
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Duration
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            {{ usesPace ? 'Pace' : 'Speed' }}
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Elev +/-
                        </th>
                        <th
                            v-if="surfaceHaveFlow"
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Avg Flow
                        </th>
                        <th
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                        >
                            Avg HR
                        </th>
                    </tr>
                </thead>

                <tbody
                    class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
                >
                    <tr
                        v-for="row in mappedSurfaceRows"
                        :key="row.key"
                        tabindex="0"
                        :aria-current="
                            selectedRowKey === row.rowKey ? 'true' : undefined
                        "
                        :data-selected="
                            selectedRowKey === row.rowKey ? 'true' : undefined
                        "
                        class="cursor-pointer transition-colors focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-zinc-500 focus-visible:[&>td]:ring-1 focus-visible:[&>td]:ring-zinc-500 focus-visible:[&>td]:ring-inset"
                        :class="
                            selectedRowKey === row.rowKey
                                ? 'bg-orange-500/10 dark:bg-orange-500/15'
                                : 'hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40'
                        "
                        title="Click to highlight on map and charts"
                        @click="
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                        @keydown.enter.self.prevent="
                            !$event.repeat &&
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                        @keydown.space.self.prevent="
                            !$event.repeat &&
                            emit('toggleRow', {
                                rowKey: row.rowKey,
                                startTime: row.startTime,
                                endTime: row.endTime,
                                label: row.rangeLabel,
                            })
                        "
                    >
                        <td
                            class="px-4 py-2.5 font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.indexLabel }}
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            <span
                                class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                :class="row.badgeClass"
                            >
                                {{ row.badgeLabel }}
                            </span>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.distanceText }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                        >
                            {{ row.durationText }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                        >
                            {{ row.paceText }}
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <span
                                class="text-emerald-600 dark:text-emerald-400"
                            >
                                +{{ row.elevGain }}
                            </span>
                            <span class="text-zinc-400"> / </span>
                            <span class="text-zinc-500 dark:text-zinc-400">
                                -{{ row.elevLoss }} {{ elevationUnit }}
                            </span>
                        </td>
                        <td
                            v-if="surfaceHaveFlow"
                            class="px-4 py-2.5 text-right whitespace-nowrap text-teal-600 dark:text-teal-400"
                        >
                            {{ row.flowText }}
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <span
                                v-if="row.hrText"
                                class="text-rose-600 dark:text-rose-400"
                            >
                                {{ row.hrText }}
                            </span>
                            <span
                                v-else
                                class="text-zinc-400 dark:text-zinc-500"
                            >
                                —
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
