<script setup lang="ts">
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import {
    formatDurationClock,
    formatHrRecovery,
    type HrRecoveryFormatted,
} from '@/lib/format';
import { intensityStyle } from '@/lib/telemetry';
import { isFiniteNumber, useUnits } from '@/lib/units';
import type { WorkoutIntervalItem } from '@/types/activity';

const props = defineProps<{
    intervals: WorkoutIntervalItem[];
    usesPace: boolean;
    isRunning: boolean;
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
    formatDistance,
    formatPace,
    formatPace100m,
    formatPaceFromSecondsPerKm,
    formatSpeed,
    formatStride,
} = useUnits();

function formatPrimaryPaceOrSpeed(speedMps: number | null): string {
    if (props.isSwimming) {
        return formatPace100m(speedMps);
    }

    return props.usesPace ? formatPace(speedMps) : formatSpeed(speedMps);
}

const mappedIntervals = computed(() =>
    props.intervals.map((interval, idx) => {
        const style = intensityStyle(interval.type);
        const indexNum = interval.index || idx + 1;
        const rowKey = `interval-${idx}`;

        const hrRecItems: HrRecoveryFormatted[] = [];
        const rec30 = formatHrRecovery(interval.hr_recovery_30s, {
            windowLabel: '30s',
            includeUnit: false,
        });
        const rec60 = formatHrRecovery(interval.hr_recovery_60s, {
            windowLabel: '60s',
            includeUnit: false,
        });

        if (rec30) {
            hrRecItems.push(rec30);
        }

        if (rec60) {
            hrRecItems.push(rec60);
        }

        const dynParts: string[] = [];

        if (
            isFiniteNumber(interval.avg_ground_contact_time) &&
            interval.avg_ground_contact_time > 0
        ) {
            dynParts.push(`${Math.round(interval.avg_ground_contact_time)} ms`);
        }

        if (
            isFiniteNumber(interval.avg_stride_length) &&
            interval.avg_stride_length > 0
        ) {
            dynParts.push(formatStride(interval.avg_stride_length));
        }

        if (
            isFiniteNumber(interval.avg_vertical_ratio) &&
            interval.avg_vertical_ratio > 0
        ) {
            dynParts.push(`${interval.avg_vertical_ratio.toFixed(1)}% VR`);
        }

        return {
            key: `interval-${interval.index}-${idx}`,
            rowKey,
            indexLabel: `#${indexNum}`,
            badgeLabel: style.label,
            badgeClass: style.badgeClass,
            rangeLabel: `${style.label} #${indexNum}`,
            startTime: interval.start_time,
            endTime: interval.end_time,
            durationText: formatDurationClock(interval.duration_seconds),
            distanceText: formatDistance(interval.distance_meters, 2),
            paceText: formatPrimaryPaceOrSpeed(interval.avg_speed),
            hasGap:
                isFiniteNumber(interval.gap_seconds_per_km) &&
                interval.gap_seconds_per_km > 0,
            gapText: formatPaceFromSecondsPerKm(interval.gap_seconds_per_km),
            avgHrText: isFiniteNumber(interval.avg_hr)
                ? String(Math.round(interval.avg_hr))
                : null,
            maxHrText: isFiniteNumber(interval.max_hr)
                ? String(Math.round(interval.max_hr))
                : null,
            hrRecItems,
            avgPowerText: isFiniteNumber(interval.avg_power)
                ? String(Math.round(interval.avg_power))
                : null,
            maxPowerText: isFiniteNumber(interval.max_power)
                ? String(Math.round(interval.max_power))
                : null,
            hasPower:
                (isFiniteNumber(interval.avg_power) &&
                    interval.avg_power > 0) ||
                (isFiniteNumber(interval.max_power) && interval.max_power > 0),
            hasRunDynamics: dynParts.length > 0,
            dynamicsText: dynParts.length > 0 ? dynParts.join(' · ') : '—',
        };
    }),
);

const columns = computed(() => {
    const rows = mappedIntervals.value;

    return {
        gap: props.isRunning && rows.some((r) => r.hasGap),
        hrRecovery: rows.some((r) => r.hrRecItems.length > 0),
        power: rows.some((r) => r.hasPower),
        runDynamics: rows.some((r) => r.hasRunDynamics),
    };
});
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm tabular-nums">
            <thead
                class="border-b border-zinc-200/80 bg-[#f7f7f5]/80 font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/50 dark:text-zinc-400"
            >
                <tr>
                    <th class="px-4 py-2.5 font-medium whitespace-nowrap">
                        Interval
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Duration
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Distance
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        {{
                            isSwimming
                                ? 'Pace /100m'
                                : usesPace
                                  ? 'Pace'
                                  : 'Speed'
                        }}
                    </th>
                    <th
                        v-if="columns.gap"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        <span
                            class="inline-flex items-center justify-end gap-1"
                        >
                            <span>GAP</span>
                            <InfoPopover topic="gap" />
                        </span>
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Avg / Max HR
                    </th>
                    <th
                        v-if="columns.hrRecovery"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        HR Rec
                    </th>
                    <th
                        v-if="columns.power"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Avg / Max Power
                    </th>
                    <th
                        v-if="columns.runDynamics"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Dynamics
                    </th>
                </tr>
            </thead>

            <tbody
                class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
            >
                <tr
                    v-for="row in mappedIntervals"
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
                        <span class="inline-flex items-center gap-2">
                            <span class="text-zinc-400 dark:text-zinc-500">
                                {{ row.indexLabel }}
                            </span>
                            <span
                                class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                :class="row.badgeClass"
                            >
                                {{ row.badgeLabel }}
                            </span>
                        </span>
                    </td>
                    <td
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.durationText }}
                    </td>
                    <td
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                    >
                        {{ row.distanceText }}
                    </td>
                    <td
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                    >
                        {{ row.paceText }}
                    </td>
                    <td
                        v-if="columns.gap"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-amber-600 dark:text-amber-400"
                    >
                        {{ row.gapText }}
                    </td>
                    <td class="px-4 py-2.5 text-right whitespace-nowrap">
                        <span
                            v-if="row.avgHrText !== null"
                            class="text-rose-600 dark:text-rose-400"
                        >
                            {{ row.avgHrText }}
                            <span
                                v-if="row.maxHrText !== null"
                                class="text-zinc-400 dark:text-zinc-500"
                            >
                                / {{ row.maxHrText }}
                            </span>
                            bpm
                        </span>
                        <span v-else class="text-zinc-400 dark:text-zinc-500">
                            —
                        </span>
                    </td>
                    <td
                        v-if="columns.hrRecovery"
                        class="px-4 py-2.5 text-right whitespace-nowrap"
                    >
                        <template v-if="row.hrRecItems.length > 0">
                            <template
                                v-for="(item, itemIdx) in row.hrRecItems"
                                :key="itemIdx"
                            >
                                <span
                                    v-if="itemIdx > 0"
                                    class="text-zinc-400 dark:text-zinc-500"
                                >
                                    /
                                </span>
                                <span :class="item.colorClass">
                                    {{ item.text }}
                                </span>
                            </template>
                        </template>
                        <span v-else class="text-zinc-400 dark:text-zinc-500">
                            —
                        </span>
                    </td>
                    <td
                        v-if="columns.power"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        <template v-if="row.avgPowerText !== null">
                            {{ row.avgPowerText }}
                            <span
                                v-if="row.maxPowerText !== null"
                                class="text-zinc-400 dark:text-zinc-500"
                            >
                                / {{ row.maxPowerText }}
                            </span>
                            W
                        </template>
                        <template v-else>—</template>
                    </td>
                    <td
                        v-if="columns.runDynamics"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-600 dark:text-zinc-400"
                    >
                        {{ row.dynamicsText }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
