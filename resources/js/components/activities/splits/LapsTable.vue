<script setup lang="ts">
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import { formatDurationClock } from '@/lib/format';
import { intensityStyle, pickLapNumber, pickLapString } from '@/lib/telemetry';
import { useUnits } from '@/lib/units';
import type { LapItem } from '@/types/activity';

const props = defineProps<{
    laps: LapItem[];
    usesPace: boolean;
    isRunning: boolean;
    isSwimming: boolean;
    cadenceUnit: string;
}>();

const {
    formatDistance,
    formatElevation,
    formatPace,
    formatPace100m,
    formatPaceFromSecondsPerKm,
    formatSpeed,
} = useUnits();

function formatPrimaryPaceOrSpeed(speedMps: number | null): string {
    if (props.isSwimming) {
        return formatPace100m(speedMps);
    }

    return props.usesPace ? formatPace(speedMps) : formatSpeed(speedMps);
}

const mappedLaps = computed(() =>
    props.laps.map((lap, index) => {
        const rawIntensity = pickLapString(lap, ['intensity']);
        const badge = rawIntensity ? intensityStyle(rawIntensity) : null;
        const avgHr = pickLapNumber(lap, ['avg_hr', 'avg_heart_rate', 'hr']);
        const avgPower = pickLapNumber(lap, ['avg_power', 'power']);
        const avgCadence = pickLapNumber(lap, ['avg_cadence', 'cadence']);
        const normalizedPower = pickLapNumber(lap, ['normalized_power']);
        const leftBalance = pickLapNumber(lap, ['left_balance']);
        const grit = pickLapNumber(lap, ['grit']);
        const avgFlow = pickLapNumber(lap, ['avg_flow']);
        const jumpCount = pickLapNumber(lap, ['jump_count']);
        const unpavedPct = pickLapNumber(lap, ['unpaved_pct']);
        const gapSec = pickLapNumber(lap, ['gap_seconds_per_km']);
        const gct = pickLapNumber(lap, ['avg_ground_contact_time']);
        const vr = pickLapNumber(lap, ['avg_vertical_ratio']);
        const execScore = pickLapNumber(lap, ['execution_score']);

        const runDynParts: string[] = [];

        if (gct !== null && gct > 0) {
            runDynParts.push(`${Math.round(gct)} ms`);
        }

        if (vr !== null && vr > 0) {
            runDynParts.push(`${vr.toFixed(1)}%`);
        }

        return {
            index,
            numberLabel: `#${index + 1}`,
            badgeLabel: badge?.label ?? null,
            badgeClass: badge?.badgeClass ?? '',
            distanceText: formatDistance(
                pickLapNumber(lap, [
                    'distance_meters',
                    'total_distance',
                    'distance',
                ]),
                2,
            ),
            durationText: formatDurationClock(
                pickLapNumber(lap, [
                    'duration_seconds',
                    'total_timer_time',
                    'total_elapsed_time',
                    'duration',
                ]),
            ),
            paceText: formatPrimaryPaceOrSpeed(
                pickLapNumber(lap, [
                    'avg_speed',
                    'enhanced_avg_speed',
                    'speed',
                ]),
            ),
            hasGap: gapSec !== null,
            gapText: formatPaceFromSecondsPerKm(gapSec),
            elevGainText: formatElevation(
                pickLapNumber(lap, [
                    'elevation_gain',
                    'total_ascent',
                    'ascent',
                ]),
            ),
            hrText: avgHr !== null ? `${Math.round(avgHr)} bpm` : '—',
            powerVal: avgPower !== null ? `${Math.round(avgPower)} W` : null,
            cadenceVal:
                avgCadence !== null
                    ? `${Math.round(avgCadence)} ${props.cadenceUnit}`
                    : null,
            hasPowerOrCadence: avgPower !== null || avgCadence !== null,
            hasNormalizedPower: (normalizedPower ?? 0) > 0,
            npText:
                (normalizedPower ?? 0) > 0
                    ? `${Math.round(normalizedPower!)} W`
                    : '—',
            hasLeftBalance: leftBalance !== null,
            lrText:
                leftBalance !== null
                    ? `${leftBalance.toFixed(1)} / ${(100 - leftBalance).toFixed(1)}%`
                    : '—',
            hasGrit: (grit ?? 0) > 0,
            gritText: (grit ?? 0) > 0 ? grit!.toFixed(1) : '—',
            hasFlow: (avgFlow ?? 0) > 0,
            flowText: (avgFlow ?? 0) > 0 ? avgFlow!.toFixed(1) : '—',
            hasJumps: (jumpCount ?? 0) > 0,
            jumpsText:
                (jumpCount ?? 0) > 0 ? String(Math.round(jumpCount!)) : '—',
            hasUnpaved: unpavedPct !== null,
            unpavedText:
                unpavedPct !== null ? `${Math.round(unpavedPct)}%` : '—',
            hasRunDynamics: runDynParts.length > 0,
            runDynamicsText:
                runDynParts.length > 0 ? runDynParts.join(' · ') : '—',
            hasExecutionScore: execScore !== null,
            execScoreText:
                execScore !== null ? `${Math.round(execScore)}%` : '—',
        };
    }),
);

const columns = computed(() => {
    const rows = mappedLaps.value;

    return {
        gap: props.isRunning && rows.some((r) => r.hasGap),
        powerOrCadence: rows.some((r) => r.hasPowerOrCadence),
        np: rows.some((r) => r.hasNormalizedPower),
        lr: rows.some((r) => r.hasLeftBalance),
        grit: rows.some((r) => r.hasGrit),
        flow: rows.some((r) => r.hasFlow),
        jumps: rows.some((r) => r.hasJumps),
        unpaved: rows.some((r) => r.hasUnpaved),
        runDynamics: rows.some((r) => r.hasRunDynamics),
        execScore: rows.some((r) => r.hasExecutionScore),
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
                        Lap
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Distance
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Time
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
                        Elev Gain
                    </th>
                    <th
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Avg HR
                    </th>
                    <th
                        v-if="columns.powerOrCadence"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Power / Cadence
                    </th>
                    <th
                        v-if="columns.np"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        NP
                    </th>
                    <th
                        v-if="columns.lr"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        L / R
                    </th>
                    <th
                        v-if="columns.grit"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Grit
                    </th>
                    <th
                        v-if="columns.flow"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Flow
                    </th>
                    <th
                        v-if="columns.jumps"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Jumps
                    </th>
                    <th
                        v-if="columns.unpaved"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Unpaved
                    </th>
                    <th
                        v-if="columns.runDynamics"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        GCT / VR
                    </th>
                    <th
                        v-if="columns.execScore"
                        class="px-4 py-2.5 text-right font-medium whitespace-nowrap"
                    >
                        Exec
                    </th>
                </tr>
            </thead>

            <tbody
                class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
            >
                <tr
                    v-for="row in mappedLaps"
                    :key="row.index"
                    class="transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                >
                    <td
                        class="px-4 py-2.5 font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                    >
                        <span class="inline-flex items-center gap-1.5">
                            <span>{{ row.numberLabel }}</span>
                            <span
                                v-if="row.badgeLabel"
                                class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                :class="row.badgeClass"
                            >
                                {{ row.badgeLabel }}
                            </span>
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
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.paceText }}
                    </td>
                    <td
                        v-if="columns.gap"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-amber-600 dark:text-amber-400"
                    >
                        {{ row.gapText }}
                    </td>
                    <td
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.elevGainText }}
                    </td>
                    <td
                        class="px-4 py-2.5 text-right whitespace-nowrap text-rose-600 dark:text-rose-400"
                    >
                        {{ row.hrText }}
                    </td>
                    <td
                        v-if="columns.powerOrCadence"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        <template v-if="row.powerVal">
                            {{ row.powerVal }}
                            <span v-if="row.cadenceVal" class="text-zinc-400">
                                · {{ row.cadenceVal }}
                            </span>
                        </template>
                        <template v-else-if="row.cadenceVal">
                            {{ row.cadenceVal }}
                        </template>
                        <template v-else>—</template>
                    </td>
                    <td
                        v-if="columns.np"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-sky-600 dark:text-sky-400"
                    >
                        {{ row.npText }}
                    </td>
                    <td
                        v-if="columns.lr"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-cyan-600 dark:text-cyan-400"
                    >
                        {{ row.lrText }}
                    </td>
                    <td
                        v-if="columns.grit"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-emerald-600 dark:text-emerald-400"
                    >
                        {{ row.gritText }}
                    </td>
                    <td
                        v-if="columns.flow"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-teal-600 dark:text-teal-400"
                    >
                        {{ row.flowText }}
                    </td>
                    <td
                        v-if="columns.jumps"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-indigo-600 dark:text-indigo-400"
                    >
                        {{ row.jumpsText }}
                    </td>
                    <td
                        v-if="columns.unpaved"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-amber-600 dark:text-amber-400"
                    >
                        {{ row.unpavedText }}
                    </td>
                    <td
                        v-if="columns.runDynamics"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                    >
                        {{ row.runDynamicsText }}
                    </td>
                    <td
                        v-if="columns.execScore"
                        class="px-4 py-2.5 text-right whitespace-nowrap text-emerald-600 dark:text-emerald-400"
                    >
                        {{ row.execScoreText }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
