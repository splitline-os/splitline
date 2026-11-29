<script setup lang="ts">
import { Gauge, Zap } from '@lucide/vue';
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import MetricTile from '@/components/activities/MetricTile.vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import { formatDurationClock, formatNumber } from '@/lib/format';
import { isFiniteNumber } from '@/lib/units';
import type { SensorAnalyticsPayload } from '@/types/activity';

type CyclingAnalytics = NonNullable<SensorAnalyticsPayload['cycling']>;

const CARD_CLASS =
    'rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40';
const SUB_CARD_CLASS =
    'rounded-md border border-zinc-200/70 bg-white/80 px-2.5 py-2 dark:border-zinc-800/80 dark:bg-[#141417]/80';

const props = defineProps<{
    cycling: CyclingAnalytics;
}>();

function formatLrPair(leftPct: number | null | undefined): string {
    if (!isFiniteNumber(leftPct)) {
        return '—';
    }

    const clamped = Math.max(0, Math.min(100, leftPct));

    return `${clamped.toFixed(1)}% / ${(100 - clamped).toFixed(1)}%`;
}

const hasPedalingMix = computed<boolean>(() => {
    const c = props.cycling;

    return (
        isFiniteNumber(c.pedaling_pct) ||
        isFiniteNumber(c.coasting_pct) ||
        isFiniteNumber(c.avg_power_excl_zeros) ||
        isFiniteNumber(c.avg_cadence_excl_zeros) ||
        isFiniteNumber(c.variability_index)
    );
});

const pedalingSegments = computed<StackedBarSegment[]>(() => {
    const c = props.cycling;
    const pedaling = isFiniteNumber(c.pedaling_pct)
        ? Math.max(0, Math.min(100, c.pedaling_pct))
        : 0;
    const coasting = isFiniteNumber(c.coasting_pct)
        ? Math.max(0, Math.min(100 - pedaling, c.coasting_pct))
        : 0;
    const stopped = Math.max(0, 100 - pedaling - coasting);

    const segments: StackedBarSegment[] = [
        {
            key: 'pedaling',
            label: 'Pedaling',
            pct: pedaling,
            barClass: 'bg-emerald-500',
            dotClass: 'bg-emerald-500',
            textClass: 'text-emerald-700 dark:text-emerald-400',
        },
        {
            key: 'coasting',
            label: 'Coasting',
            pct: coasting,
            barClass: 'bg-amber-500',
            dotClass: 'bg-amber-500',
            textClass: 'text-amber-700 dark:text-amber-400',
        },
    ];

    if (stopped >= 0.5) {
        segments.push({
            key: 'stopped',
            label: 'Stopped',
            pct: stopped,
            barClass: 'bg-zinc-400 dark:bg-zinc-600',
            dotClass: 'bg-zinc-400 dark:bg-zinc-500',
            textClass: 'text-zinc-500 dark:text-zinc-400',
        });
    }

    return segments;
});

const viToneClass = computed<string>(() => {
    const vi = props.cycling.variability_index;

    if (!isFiniteNumber(vi)) {
        return 'text-zinc-900 dark:text-zinc-100';
    }

    if (vi <= 1.05) {
        return 'text-emerald-700 dark:text-emerald-400';
    }

    return vi <= 1.15
        ? 'text-sky-700 dark:text-sky-400'
        : 'text-amber-700 dark:text-amber-400';
});

const hasAnaerobicBlock = computed<boolean>(() => {
    const c = props.cycling;

    return (
        isFiniteNumber(c.time_above_ftp_seconds) ||
        isFiniteNumber(c.work_above_ftp_kj) ||
        isFiniteNumber(c.surges_count) ||
        isFiniteNumber(c.w_prime_min_pct)
    );
});

const wPrimeToneClass = computed<string>(() => {
    const minPct = props.cycling.w_prime_min_pct;

    if (!isFiniteNumber(minPct)) {
        return 'text-zinc-900 dark:text-zinc-100';
    }

    if (minPct < 25) {
        return 'text-rose-700 dark:text-rose-400';
    }

    return minPct < 50
        ? 'text-amber-700 dark:text-amber-400'
        : 'text-emerald-700 dark:text-emerald-400';
});

const hasTorqueQuadrant = computed<boolean>(() => {
    const c = props.cycling;

    return (
        isFiniteNumber(c.avg_torque_nm) ||
        isFiniteNumber(c.max_torque_nm) ||
        isFiniteNumber(c.avg_pedal_force_n) ||
        Boolean(c.quadrant_pct)
    );
});

const quadrantCells = computed(() => {
    const q = props.cycling.quadrant_pct;

    if (!q) {
        return [];
    }

    return [
        {
            code: 'Q2',
            hint: 'High Force / Slow',
            pct: Math.max(0, Math.min(100, q.q2_high_force_slow)),
            barClass: 'bg-amber-500',
            textClass: 'text-amber-700 dark:text-amber-400',
        },
        {
            code: 'Q1',
            hint: 'High Force / Fast',
            pct: Math.max(0, Math.min(100, q.q1_high_force_fast)),
            barClass: 'bg-rose-500',
            textClass: 'text-rose-700 dark:text-rose-400',
        },
        {
            code: 'Q3',
            hint: 'Low Force / Slow',
            pct: Math.max(0, Math.min(100, q.q3_low_force_slow)),
            barClass: 'bg-zinc-400 dark:bg-zinc-500',
            textClass: 'text-zinc-700 dark:text-zinc-300',
        },
        {
            code: 'Q4',
            hint: 'Low Force / Fast',
            pct: Math.max(0, Math.min(100, q.q4_low_force_fast)),
            barClass: 'bg-sky-500',
            textClass: 'text-sky-700 dark:text-sky-400',
        },
    ];
});

const hasLrStability = computed<boolean>(
    () =>
        isFiniteNumber(props.cycling.lr_balance_low_power) ||
        isFiniteNumber(props.cycling.lr_balance_high_power),
);

const lrLabels = computed(() =>
    props.cycling.lr_balance_threshold_basis === 'ftp'
        ? { low: 'Easy (<60% FTP)', high: 'Hard (≥85% FTP)' }
        : { low: 'Lower Power (≤P35)', high: 'Higher Power (≥P75)' },
);
</script>

<template>
    <div class="space-y-3">
        <div class="flex items-center gap-1.5">
            <Zap class="size-3.5 text-amber-500" />
            <h3
                class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
            >
                Cycling Power &amp; Pedaling Mechanics
            </h3>
        </div>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
            <!-- Pedaling vs Coasting + VI -->
            <div v-if="hasPedalingMix" :class="CARD_CLASS">
                <div class="mb-2 flex items-center justify-between gap-2">
                    <span
                        class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Pedaling vs Coasting
                    </span>
                    <span
                        v-if="isFiniteNumber(cycling.pedaling_seconds)"
                        class="font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                    >
                        {{ formatDurationClock(cycling.pedaling_seconds) }}
                        active
                    </span>
                </div>

                <StackedBar :segments="pedalingSegments" />

                <div
                    class="mt-3 grid grid-cols-3 gap-2 border-t border-zinc-200/70 pt-2.5 dark:border-zinc-800/70"
                >
                    <MetricTile
                        v-if="isFiniteNumber(cycling.avg_power_excl_zeros)"
                        label="Avg Power (excl. 0s)"
                        :value="`${Math.round(cycling.avg_power_excl_zeros)} W`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.avg_cadence_excl_zeros)"
                        label="Avg Cadence (excl. 0s)"
                        :value="`${Math.round(cycling.avg_cadence_excl_zeros)} rpm`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.variability_index)"
                        label="VI"
                        info-topic="variability_index"
                        :value="cycling.variability_index.toFixed(2)"
                        :value-class="viToneClass"
                    />
                </div>
            </div>

            <!-- Anaerobic Surges & W' Balance -->
            <div v-if="hasAnaerobicBlock" :class="CARD_CLASS">
                <div class="mb-2.5 flex items-center justify-between gap-2">
                    <div
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>Anaerobic Surges &amp; W′ Balance</span>
                        <InfoPopover topic="w_prime_bal" />
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span
                            v-if="isFiniteNumber(cycling.ftp_used)"
                            class="rounded bg-zinc-200/70 px-1.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            FTP {{ Math.round(cycling.ftp_used) }} W
                        </span>
                        <span
                            v-if="isFiniteNumber(cycling.w_prime_min_pct)"
                            class="rounded bg-zinc-200/70 px-1.5 py-0.5 font-mono text-[10px] text-zinc-500 tabular-nums dark:bg-zinc-800 dark:text-zinc-400"
                        >
                            W′ = {{ cycling.w_prime_assumed_kj ?? 20 }} kJ
                            (assumed)
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <MetricTile
                        v-if="isFiniteNumber(cycling.time_above_ftp_seconds)"
                        label="Time > FTP"
                        info-topic="time_above_ftp"
                        :value="
                            formatDurationClock(cycling.time_above_ftp_seconds)
                        "
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.work_above_ftp_kj)"
                        label="Work > FTP"
                        info-topic="time_above_ftp"
                        :value="`${formatNumber(cycling.work_above_ftp_kj, 1)} kJ`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.surges_count)"
                        label="Surges"
                        info-topic="anaerobic_surges"
                        :value="formatNumber(cycling.surges_count, 0)"
                        sub="≥120% FTP"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.w_prime_min_pct)"
                        label="Min W′ Bal"
                        info-topic="w_prime_bal"
                        :value="`${Math.round(cycling.w_prime_min_pct)}%`"
                        :value-class="wPrimeToneClass"
                    />
                </div>

                <div
                    v-if="isFiniteNumber(cycling.w_prime_min_pct)"
                    class="mt-3"
                >
                    <div
                        class="h-1.5 w-full overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
                    >
                        <div
                            class="h-full rounded-full transition-all"
                            :class="
                                cycling.w_prime_min_pct < 25
                                    ? 'bg-rose-500'
                                    : cycling.w_prime_min_pct < 50
                                      ? 'bg-amber-500'
                                      : 'bg-emerald-500'
                            "
                            :style="{
                                width: `${Math.max(4, Math.min(100, cycling.w_prime_min_pct))}%`,
                            }"
                        />
                    </div>
                </div>
            </div>

            <!-- Torque & Quadrant Analysis -->
            <div v-if="hasTorqueQuadrant" :class="CARD_CLASS">
                <div class="mb-2.5 flex items-center justify-between gap-2">
                    <div
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>Torque &amp; Quadrant Analysis</span>
                        <InfoPopover topic="quadrant_analysis" />
                    </div>
                    <span
                        v-if="isFiniteNumber(cycling.crank_length_mm)"
                        class="font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                    >
                        {{ formatNumber(cycling.crank_length_mm, 1) }} mm crank
                    </span>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    <MetricTile
                        v-if="isFiniteNumber(cycling.avg_torque_nm)"
                        label="Avg Torque"
                        info-topic="crank_torque"
                        :value="`${formatNumber(cycling.avg_torque_nm, 1)} Nm`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.max_torque_nm)"
                        label="Max Torque"
                        :value="`${formatNumber(cycling.max_torque_nm, 1)} Nm`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(cycling.avg_pedal_force_n)"
                        label="Avg Force"
                        :value="`${Math.round(cycling.avg_pedal_force_n)} N`"
                    />
                </div>

                <div
                    v-if="quadrantCells.length > 0"
                    class="mt-3 grid grid-cols-2 gap-2"
                >
                    <div
                        v-for="cell in quadrantCells"
                        :key="cell.code"
                        :class="SUB_CARD_CLASS"
                    >
                        <div
                            class="flex items-center justify-between gap-1 font-mono text-[10px]"
                        >
                            <span class="font-semibold" :class="cell.textClass">
                                {{ cell.code }}
                            </span>
                            <span
                                class="font-semibold text-zinc-900 tabular-nums dark:text-zinc-100"
                            >
                                {{ formatNumber(cell.pct, 1) }}%
                            </span>
                        </div>
                        <div
                            class="mt-0.5 truncate font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                        >
                            {{ cell.hint }}
                        </div>
                        <div
                            class="mt-1.5 h-1 w-full overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
                        >
                            <div
                                class="h-full rounded-full"
                                :class="cell.barClass"
                                :style="{ width: `${cell.pct}%` }"
                            />
                        </div>
                    </div>
                </div>
            </div>

            <!-- L/R Balance Stability -->
            <div v-if="hasLrStability" :class="CARD_CLASS">
                <div class="mb-2.5 flex items-center justify-between gap-2">
                    <span
                        class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        L / R Balance Stability
                    </span>
                    <Gauge class="size-3.5 text-zinc-400" />
                </div>

                <div class="space-y-1.5">
                    <div
                        class="font-mono text-[10px] text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        By Intensity
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div :class="SUB_CARD_CLASS">
                            <MetricTile
                                :label="lrLabels.low"
                                :value="
                                    formatLrPair(cycling.lr_balance_low_power)
                                "
                                compact
                            />
                        </div>
                        <div :class="SUB_CARD_CLASS">
                            <MetricTile
                                :label="lrLabels.high"
                                :value="
                                    formatLrPair(cycling.lr_balance_high_power)
                                "
                                compact
                            />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
