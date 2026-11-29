<script setup lang="ts">
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import { formatNumber } from '@/lib/format';
import { useUnits } from '@/lib/units';
import type { SplitItem } from '@/types/activity';

const props = defineProps<{
    splits: SplitItem[];
    splitsAreKm: boolean;
    usesPace: boolean;
    isRunning: boolean;
    isSwimming: boolean;
    accentHex: string;
    cadenceUnit: string;
}>();

const {
    distanceUnit,
    elevationUnit,
    distanceFromMeters,
    elevationFromMeters,
    formatPace100m,
    formatPaceSeconds,
    formatSpeed,
} = useUnits();

const fullSplitThresholdMeters = computed<number>(() =>
    props.splitsAreKm ? 950 : 1528,
);

const splitsHavePower = computed<boolean>(() =>
    props.splits.some((s) => s.avg_power !== null && s.avg_power > 0),
);
const splitsHaveCadence = computed<boolean>(() =>
    props.splits.some((s) => s.avg_cadence !== null && s.avg_cadence > 0),
);
const splitsHaveGap = computed<boolean>(
    () => props.isRunning && props.splits.some((s) => s.gap_seconds !== null),
);

const speedBounds = computed<{ min: number; max: number }>(() => {
    const speeds = props.splits
        .map((s) => s.avg_speed)
        .filter((v) => Number.isFinite(v) && v > 0);

    if (speeds.length === 0) {
        return { min: 0, max: 1 };
    }

    return {
        min: Math.min(...speeds),
        max: Math.max(...speeds),
    };
});

const mappedRows = computed(() => {
    const { min, max } = speedBounds.value;

    return props.splits.map((split) => {
        const barWidthPct =
            max <= 0
                ? 0
                : max === min
                  ? 75
                  : Math.round(
                        28 + ((split.avg_speed - min) / (max - min)) * 72,
                    );

        const partialDistText =
            split.distance_meters < fullSplitThresholdMeters.value
                ? props.splitsAreKm
                    ? `(${formatNumber(split.distance_meters / 1000, 2)} km)`
                    : `(${formatNumber(distanceFromMeters(split.distance_meters), 2)} ${distanceUnit.value})`
                : null;

        return {
            key: split.label,
            label: split.label,
            partialDistText,
            paceText: props.isSwimming
                ? formatPace100m(split.avg_speed)
                : props.usesPace
                  ? formatPaceSeconds(split.pace_seconds)
                  : formatSpeed(split.avg_speed),
            gapText: formatPaceSeconds(split.gap_seconds),
            barWidthPct,
            gradeText: `${split.avg_grade > 0 ? '+' : ''}${split.avg_grade.toFixed(1)}%`,
            elevGain: Math.round(elevationFromMeters(split.elevation_gain)),
            elevLoss: Math.round(elevationFromMeters(split.elevation_loss)),
            hrText:
                split.avg_hr !== null
                    ? `${Math.round(split.avg_hr)} bpm`
                    : null,
            powerText:
                split.avg_power !== null
                    ? `${Math.round(split.avg_power)} W`
                    : '—',
            cadenceText:
                split.avg_cadence !== null
                    ? `${Math.round(split.avg_cadence)} ${props.cadenceUnit}`
                    : '—',
        };
    });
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
                        {{ splitsAreKm ? 'Km' : 'Mile' }}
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
                        v-if="splitsHaveGap"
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
                        class="hidden w-36 px-4 py-2.5 font-medium whitespace-nowrap sm:table-cell"
                    >
                        {{ isSwimming || usesPace ? 'Pace' : 'Speed' }}
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Grade
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Elev +/-
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Avg HR
                    </th>
                    <th
                        v-if="splitsHavePower"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Power
                    </th>
                    <th
                        v-if="splitsHaveCadence"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Cadence
                    </th>
                </tr>
            </thead>

            <tbody
                class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
            >
                <tr
                    v-for="row in mappedRows"
                    :key="row.key"
                    class="transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                >
                    <td
                        class="px-4 py-2.5 font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                    >
                        {{ row.label }}
                        <span
                            v-if="row.partialDistText"
                            class="ml-1 text-[10px] text-zinc-400 dark:text-zinc-500"
                        >
                            {{ row.partialDistText }}
                        </span>
                    </td>
                    <td
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                    >
                        {{ row.paceText }}
                    </td>
                    <td
                        v-if="splitsHaveGap"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-amber-600 dark:text-amber-400"
                    >
                        {{ row.gapText }}
                    </td>
                    <td class="hidden px-4 py-2.5 sm:table-cell">
                        <div
                            class="h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800"
                        >
                            <div
                                class="h-full rounded-full"
                                :style="{
                                    width: `${row.barWidthPct}%`,
                                    backgroundColor: accentHex,
                                }"
                            />
                        </div>
                    </td>
                    <td
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-600 dark:text-zinc-400"
                    >
                        {{ row.gradeText }}
                    </td>
                    <td class="px-4 py-2.5 text-right whitespace-nowrap">
                        <span class="text-emerald-600 dark:text-emerald-400">
                            +{{ row.elevGain }}
                        </span>
                        <span class="text-zinc-400"> / </span>
                        <span class="text-zinc-500 dark:text-zinc-400">
                            -{{ row.elevLoss }} {{ elevationUnit }}
                        </span>
                    </td>
                    <td class="px-4 py-2.5 text-right whitespace-nowrap">
                        <span
                            v-if="row.hrText"
                            class="text-rose-600 dark:text-rose-400"
                        >
                            {{ row.hrText }}
                        </span>
                        <span v-else class="text-zinc-400 dark:text-zinc-500">
                            —
                        </span>
                    </td>
                    <td
                        v-if="splitsHavePower"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.powerText }}
                    </td>
                    <td
                        v-if="splitsHaveCadence"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.cadenceText }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
