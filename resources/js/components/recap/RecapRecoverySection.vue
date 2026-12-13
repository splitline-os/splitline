<script setup lang="ts">
import {
    Activity as ActivityIcon,
    BatteryCharging,
    Footprints,
    Gauge,
    HeartPulse,
    Moon,
    Sparkles,
    Zap,
} from '@lucide/vue';
import type { EChartsOption, SeriesOption } from 'echarts';
import { type Component, computed } from 'vue';
import { MONTH_SHORT_NAMES } from '@/components/charts/annualSummaryTypes';
import BaseChart from '@/components/charts/BaseChart.vue';
import { useChartTheme } from '@/composables/useChartTheme';
import {
    formatDurationHuman,
    formatNumber,
    formatShortDate,
    formatSignedNumber,
} from '@/lib/format';
import type { RecapHealth, RecapRecoveryInsights } from '@/types/recap';

const props = defineProps<{
    selectedYear: number;
    health: RecapHealth;
    recovery: RecapRecoveryInsights;
}>();

const theme = useChartTheme();

function formatSleepHours(hours: number | null): string {
    if (hours === null || !Number.isFinite(hours) || hours <= 0) {
        return '—';
    }

    return formatDurationHuman(hours * 3600);
}

const hasMonthlySleep = computed<boolean>(() =>
    props.recovery.monthly_sleep.some(
        (m) => m.avg_hours !== null && m.avg_hours > 0,
    ),
);

const hasSleepStages = computed<boolean>(() =>
    props.recovery.monthly_sleep.some((m) => m.stage_nights > 0),
);

const hasUnstagedSleepMonths = computed<boolean>(
    () =>
        hasSleepStages.value &&
        props.recovery.monthly_sleep.some(
            (m) =>
                m.avg_hours !== null && m.avg_hours > 0 && m.stage_nights === 0,
        ),
);

const SLEEP_STAGE_SERIES = [
    { key: 'deep_hours' as const, name: 'Deep', color: '#6366f1' },
    { key: 'rem_hours' as const, name: 'REM', color: '#8b5cf6' },
    { key: 'light_hours' as const, name: 'Light', color: '#38bdf8' },
];

const sleepChartOption = computed<EChartsOption>(() => {
    const months = props.recovery.monthly_sleep;
    const stacked = hasSleepStages.value;

    const series: SeriesOption[] = stacked
        ? [
              ...SLEEP_STAGE_SERIES.map((stage, idx) => ({
                  name: stage.name,
                  type: 'bar' as const,
                  stack: 'sleep',
                  barMaxWidth: 26,
                  itemStyle: {
                      color: stage.color,
                      ...(idx === SLEEP_STAGE_SERIES.length - 1
                          ? { borderRadius: [4, 4, 0, 0] }
                          : {}),
                  },
                  data: months.map((m) => {
                      const val = m[stage.key];

                      return m.stage_nights > 0 && val !== null
                          ? Number(val.toFixed(2))
                          : null;
                  }),
              })),
              ...(hasUnstagedSleepMonths.value
                  ? [
                        {
                            name: 'Unstaged',
                            type: 'bar' as const,
                            stack: 'sleep',
                            barMaxWidth: 26,
                            itemStyle: {
                                color: '#94a3b8',
                                borderRadius: [4, 4, 0, 0],
                            },
                            data: months.map((m) =>
                                m.stage_nights === 0 &&
                                m.avg_hours !== null &&
                                m.avg_hours > 0
                                    ? Number(m.avg_hours.toFixed(2))
                                    : null,
                            ),
                        },
                    ]
                  : []),
          ]
        : [
              {
                  name: 'Avg Sleep',
                  type: 'bar',
                  barMaxWidth: 26,
                  itemStyle: {
                      color: '#6366f1',
                      borderRadius: [5, 5, 1, 1],
                  },
                  data: months.map((m) =>
                      m.avg_hours !== null
                          ? Number(m.avg_hours.toFixed(2))
                          : null,
                  ),
              },
          ];

    return {
        animationDuration: 450,
        legend: stacked
            ? theme.baseLegend({
                  top: 0,
                  right: 0,
                  left: 'auto',
                  itemGap: 14,
              })
            : { show: false },
        grid: {
            top: stacked ? 30 : 16,
            right: 10,
            bottom: 10,
            left: 8,
            containLabel: true,
        },
        tooltip: {
            trigger: 'axis',
            axisPointer: { type: 'shadow' },
            formatter: (params: unknown) => {
                const list = theme.normalizeTooltipParams<{
                    dataIndex?: number;
                }>(params);
                const idx = list[0]?.dataIndex ?? 0;
                const bucket = months[idx];

                if (!bucket || bucket.avg_hours === null) {
                    return '';
                }

                const monthLabel = MONTH_SHORT_NAMES[bucket.month - 1] ?? '';
                const lines = [
                    `<div style="font-weight:600;margin-bottom:4px;">${monthLabel} ${props.selectedYear}</div>`,
                    `<div>Avg sleep: <strong>${formatSleepHours(bucket.avg_hours)}</strong></div>`,
                ];

                if (bucket.stage_nights > 0) {
                    const stageParts = SLEEP_STAGE_SERIES.flatMap((stage) => {
                        const val = bucket[stage.key];

                        return val !== null
                            ? [`${stage.name} ${formatSleepHours(val)}`]
                            : [];
                    });

                    if (stageParts.length > 0) {
                        const coverageNote =
                            bucket.stage_nights < bucket.nights
                                ? ` (${bucket.stage_nights}/${bucket.nights} nights)`
                                : '';
                        lines.push(
                            `<div style="opacity:0.8;font-size:11px;margin-top:2px;">${stageParts.join(' · ')}${coverageNote}</div>`,
                        );
                    }
                }

                const metaParts: string[] = [];

                if (bucket.nights > 0) {
                    metaParts.push(`${formatNumber(bucket.nights)} nights`);
                }

                if (bucket.avg_score !== null) {
                    metaParts.push(`Score ${bucket.avg_score.toFixed(0)}`);
                }

                if (metaParts.length > 0) {
                    lines.push(
                        `<div style="opacity:0.7;font-size:10px;margin-top:3px;">${metaParts.join(' · ')}</div>`,
                    );
                }

                return lines.join('');
            },
        },
        xAxis: {
            type: 'category',
            data: months.map((m) => MONTH_SHORT_NAMES[m.month - 1] ?? ''),
            axisLine: { show: false },
            axisTick: { show: false },
            axisLabel: theme.axisLabelStyle({ fontSize: 10 }),
        },
        yAxis: {
            type: 'value',
            splitNumber: 4,
            axisLine: { show: false },
            axisTick: { show: false },
            splitLine: theme.splitLineStyle({ type: 'dashed' }),
            axisLabel: {
                ...theme.axisLabelStyle({ fontSize: 10 }),
                formatter: (val: number) => `${val}h`,
            },
        },
        series,
    };
});

const sleepTrainingLink = computed<{
    headline: string;
    detail: string | null;
    toneClass: string;
} | null>(() => {
    const diff = props.recovery.sleep_after_late_workout_diff_minutes;
    const trainHours = props.recovery.training_day_avg_sleep_hours;
    const restHours = props.recovery.rest_day_avg_sleep_hours;

    const comparisonDetail =
        trainHours !== null && restHours !== null
            ? `Training days ${formatSleepHours(trainHours)} vs rest days ${formatSleepHours(restHours)}`
            : null;

    if (diff !== null) {
        const rounded = Math.round(diff);

        if (rounded === 0) {
            return {
                headline: 'Same average sleep on nights after 19:00+ starts',
                detail: comparisonDetail,
                toneClass:
                    'border-zinc-200/80 bg-white/80 text-zinc-700 dark:border-zinc-800 dark:bg-zinc-950/60 dark:text-zinc-200',
            };
        }

        const direction = rounded < 0 ? 'less' : 'more';

        return {
            headline: `${Math.abs(rounded)} min ${direction} sleep on nights after 19:00+ starts`,
            detail: comparisonDetail,
            toneClass:
                rounded < 0
                    ? 'border-amber-500/25 bg-amber-500/[0.06] text-amber-800 dark:border-amber-500/25 dark:bg-amber-500/[0.08] dark:text-amber-200'
                    : 'border-emerald-500/25 bg-emerald-500/[0.06] text-emerald-800 dark:border-emerald-500/25 dark:bg-emerald-500/[0.08] dark:text-emerald-200',
        };
    }

    if (trainHours !== null && restHours !== null) {
        const diffMins = Math.round((trainHours - restHours) * 60);
        const summary =
            diffMins === 0
                ? 'Same average sleep on training and rest days'
                : `${Math.abs(diffMins)} min ${diffMins > 0 ? 'more' : 'less'} average sleep on training days`;

        return {
            headline: summary,
            detail: comparisonDetail,
            toneClass:
                'border-indigo-500/25 bg-indigo-500/[0.06] text-indigo-800 dark:border-indigo-500/25 dark:bg-indigo-500/[0.08] dark:text-indigo-200',
        };
    }

    return null;
});

const hasBodyBatteryCard = computed<boolean>(
    () => props.recovery.body_battery.sample_days > 0,
);

const bodyBatteryRange = computed<{
    low: number;
    peak: number;
    widthPct: number;
} | null>(() => {
    const bb = props.recovery.body_battery;

    if (bb.avg_low === null || bb.avg_peak === null) {
        return null;
    }

    const low = Math.min(100, Math.max(0, Math.round(bb.avg_low)));
    const peak = Math.min(100, Math.max(low, Math.round(bb.avg_peak)));

    return {
        low,
        peak,
        widthPct: Math.max(4, peak - low),
    };
});

const stepTiers = computed(() => {
    const steps = props.recovery.steps;

    return [
        {
            key: 'under_8k',
            label: '<8k',
            pct: steps.tier_under_8k_pct,
            colorClass: 'bg-zinc-400/75 dark:bg-zinc-600',
        },
        {
            key: '8k_10k',
            label: '8k-10k',
            pct: steps.tier_8k_10k_pct,
            colorClass: 'bg-sky-400 dark:bg-sky-500',
        },
        {
            key: '10k_15k',
            label: '10k-15k',
            pct: steps.tier_10k_15k_pct,
            colorClass: 'bg-emerald-500 dark:bg-emerald-400',
        },
        {
            key: '15k_plus',
            label: '15k+',
            pct: steps.tier_15k_plus_pct,
            colorClass: 'bg-amber-500 dark:bg-amber-400',
        },
    ];
});

const hasStepTiers = computed<boolean>(() =>
    stepTiers.value.some((tier) => tier.pct > 0),
);

const hasStepsCard = computed<boolean>(
    () =>
        props.health.total_steps > 0 ||
        props.recovery.steps.goal_tracked_days > 0,
);

interface VitalCard {
    key: string;
    label: string;
    icon: Component;
    iconClass: string;
    value: string;
    unit: string | null;
    subtext: string | null;
}

const vitalCards = computed<VitalCard[]>(() => {
    const cards: VitalCard[] = [
        {
            key: 'rhr',
            label: 'Resting HR',
            icon: HeartPulse,
            iconClass: 'text-rose-500',
            value:
                props.health.avg_resting_hr !== null
                    ? props.health.avg_resting_hr.toFixed(1)
                    : '—',
            unit: props.health.avg_resting_hr !== null ? 'bpm' : null,
            subtext: null,
        },
        {
            key: 'hrv',
            label: 'Overnight HRV',
            icon: ActivityIcon,
            iconClass: 'text-violet-500',
            value:
                props.health.avg_hrv !== null
                    ? props.health.avg_hrv.toFixed(1)
                    : '—',
            unit: props.health.avg_hrv !== null ? 'ms' : null,
            subtext: null,
        },
        {
            key: 'vo2',
            label: 'Peak VO₂ Max',
            icon: Zap,
            iconClass: 'text-amber-500',
            value:
                props.health.peak_vo2_max !== null
                    ? props.health.peak_vo2_max.toFixed(1)
                    : '—',
            unit: null,
            subtext: props.health.peak_vo2_max_sport
                ? `${props.health.peak_vo2_max_sport}${props.health.peak_vo2_max_date ? ` · ${formatShortDate(props.health.peak_vo2_max_date)}` : ''}`
                : 'mL/kg/min',
        },
    ];

    if (props.recovery.avg_stress !== null) {
        cards.push({
            key: 'stress',
            label: 'Avg Stress',
            icon: Gauge,
            iconClass: 'text-sky-500',
            value: String(Math.round(props.recovery.avg_stress)),
            unit: '/ 100',
            subtext: null,
        });
    }

    return cards;
});
</script>

<template>
    <section
        class="rounded-xl border border-zinc-200/90 bg-white p-5 dark:border-zinc-800/80 dark:bg-[#141417]"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2
                class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
            >
                Recovery
            </h2>

            <span
                v-if="health.sleep_nights > 0"
                class="font-mono text-[11px] text-zinc-400 tabular-nums dark:text-zinc-500"
            >
                {{ formatNumber(health.sleep_nights) }} tracked
                {{ health.sleep_nights === 1 ? 'night' : 'nights' }}
            </span>
        </div>

        <div class="mt-4 grid gap-4 xl:grid-cols-12">
            <div
                class="flex flex-col justify-between rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 xl:col-span-7 dark:border-zinc-800/80 dark:bg-zinc-900/40"
            >
                <div>
                    <div
                        class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
                    >
                        <div>
                            <span
                                class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Sleep
                            </span>
                            <div class="mt-1 flex items-baseline gap-2">
                                <span
                                    class="text-2xl font-bold tracking-tight text-zinc-950 tabular-nums dark:text-white"
                                >
                                    {{
                                        formatSleepHours(health.avg_sleep_hours)
                                    }}
                                </span>
                                <span
                                    class="font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                                >
                                    avg / night
                                </span>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                v-if="health.avg_sleep_score !== null"
                                class="inline-flex items-center gap-1 rounded-full border border-indigo-500/30 bg-indigo-500/12 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-indigo-700 tabular-nums dark:text-indigo-300"
                            >
                                Score
                                {{ health.avg_sleep_score.toFixed(0) }}
                            </span>
                            <span
                                v-if="
                                    recovery.usual_bedtime &&
                                    recovery.usual_wake_time
                                "
                                class="inline-flex items-center gap-1 rounded-full border border-zinc-200/90 bg-white px-2.5 py-0.5 font-mono text-[11px] font-medium text-zinc-700 tabular-nums dark:border-zinc-800 dark:bg-zinc-950/70 dark:text-zinc-300"
                            >
                                <Moon class="size-3 text-indigo-400" />
                                {{ recovery.usual_bedtime }}-{{
                                    recovery.usual_wake_time
                                }}
                            </span>
                        </div>
                    </div>

                    <div v-if="hasMonthlySleep" class="mt-3">
                        <BaseChart
                            :option="sleepChartOption"
                            :height="215"
                            aria-label="Monthly sleep duration and stages"
                        />
                    </div>
                    <div
                        v-else
                        class="mt-4 flex h-44 items-center justify-center rounded-xl border border-dashed border-zinc-200/90 font-mono text-xs text-zinc-400 dark:border-zinc-800 dark:text-zinc-500"
                    >
                        No sleep data.
                    </div>
                </div>

                <div class="mt-4 space-y-2.5">
                    <div class="grid grid-cols-2 gap-2.5">
                        <div
                            class="rounded-lg border border-zinc-200/80 bg-white/80 px-3 py-2.5 dark:border-zinc-800/80 dark:bg-zinc-950/50"
                        >
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Longest Night
                            </span>
                            <div
                                class="mt-0.5 flex items-baseline justify-between gap-2"
                            >
                                <span
                                    class="font-mono text-sm font-bold text-zinc-950 tabular-nums dark:text-white"
                                >
                                    {{
                                        formatSleepHours(
                                            recovery.longest_sleep_hours,
                                        )
                                    }}
                                </span>
                                <span
                                    v-if="recovery.longest_sleep_date"
                                    class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                                >
                                    {{
                                        formatShortDate(
                                            recovery.longest_sleep_date,
                                        )
                                    }}
                                </span>
                            </div>
                        </div>

                        <div
                            class="rounded-lg border border-zinc-200/80 bg-white/80 px-3 py-2.5 dark:border-zinc-800/80 dark:bg-zinc-950/50"
                        >
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Nights ≥ 7h
                            </span>
                            <div class="mt-0.5">
                                <span
                                    class="font-mono text-sm font-bold text-zinc-950 tabular-nums dark:text-white"
                                >
                                    {{
                                        recovery.nights_over_7h_pct !== null
                                            ? `${recovery.nights_over_7h_pct.toFixed(0)}%`
                                            : '—'
                                    }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="sleepTrainingLink"
                        :class="[
                            'flex items-start gap-2.5 rounded-lg border px-3 py-2.5 text-xs',
                            sleepTrainingLink.toneClass,
                        ]"
                    >
                        <Sparkles class="mt-0.5 size-3.5 shrink-0" />
                        <div class="min-w-0">
                            <p class="font-medium">
                                {{ sleepTrainingLink.headline }}
                            </p>
                            <p
                                v-if="sleepTrainingLink.detail"
                                class="mt-0.5 font-mono text-[10px] tabular-nums opacity-75"
                            >
                                {{ sleepTrainingLink.detail }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex flex-col gap-3 xl:col-span-5">
                <div
                    v-if="hasBodyBatteryCard"
                    class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800/80 dark:bg-zinc-900/40"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5">
                            <BatteryCharging
                                class="size-3.5 text-emerald-500"
                            />
                            <span
                                class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Body Battery
                            </span>
                        </div>
                        <span
                            class="font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                        >
                            {{
                                formatNumber(recovery.body_battery.sample_days)
                            }}d avg
                        </span>
                    </div>

                    <div v-if="bodyBatteryRange" class="mt-3">
                        <div
                            class="mb-1.5 flex items-center justify-between font-mono text-xs font-semibold tabular-nums"
                        >
                            <span class="text-amber-600 dark:text-amber-400">
                                Low {{ bodyBatteryRange.low }}
                            </span>
                            <span
                                class="text-emerald-600 dark:text-emerald-400"
                            >
                                Peak {{ bodyBatteryRange.peak }}
                            </span>
                        </div>

                        <div
                            class="relative h-3 w-full overflow-hidden rounded-full bg-zinc-200/85 dark:bg-zinc-800"
                        >
                            <div
                                class="absolute inset-y-0 rounded-full bg-linear-to-r from-amber-400 via-emerald-400 to-emerald-500"
                                :style="{
                                    left: `${bodyBatteryRange.low}%`,
                                    width: `${bodyBatteryRange.widthPct}%`,
                                }"
                            />
                        </div>

                        <div
                            class="mt-1 flex justify-between font-mono text-[9px] text-zinc-400 tabular-nums dark:text-zinc-500"
                        >
                            <span>0</span>
                            <span>50</span>
                            <span>100</span>
                        </div>
                    </div>

                    <div
                        class="mt-3 grid grid-cols-2 gap-4 border-t border-zinc-200/70 pt-2.5 font-mono text-[11px] tabular-nums dark:border-zinc-800/80"
                    >
                        <div
                            class="flex items-center justify-between gap-2 border-r border-zinc-200/80 pr-4 dark:border-zinc-800/80"
                        >
                            <span class="text-zinc-500 dark:text-zinc-400">
                                Avg Drain
                            </span>
                            <span
                                class="font-semibold text-zinc-800 dark:text-zinc-200"
                            >
                                {{
                                    recovery.body_battery.avg_drain !== null
                                        ? `-${Math.round(recovery.body_battery.avg_drain)}`
                                        : '—'
                                }}
                            </span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-zinc-500 dark:text-zinc-400">
                                Sleep Charge
                            </span>
                            <span
                                :class="
                                    (recovery.body_battery.avg_sleep_charge ??
                                        0) < 0
                                        ? 'font-semibold text-rose-700 dark:text-rose-300'
                                        : 'font-semibold text-emerald-700 dark:text-emerald-300'
                                "
                            >
                                {{
                                    formatSignedNumber(
                                        recovery.body_battery.avg_sleep_charge,
                                        0,
                                    )
                                }}
                            </span>
                        </div>
                    </div>
                </div>

                <div
                    v-if="hasStepsCard"
                    class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800/80 dark:bg-zinc-900/40"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5">
                            <Footprints class="size-3.5 text-emerald-500" />
                            <span
                                class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Steps
                            </span>
                        </div>

                        <span
                            v-if="recovery.steps.goal_hit_pct !== null"
                            class="rounded-full border border-emerald-500/25 bg-emerald-500/12 px-2 py-0.5 font-mono text-[10px] font-semibold text-emerald-700 tabular-nums dark:text-emerald-300"
                        >
                            {{ recovery.steps.goal_hit_pct.toFixed(0) }}% goal
                            hit
                        </span>
                    </div>

                    <div
                        class="mt-2 flex flex-wrap items-baseline justify-between gap-2"
                    >
                        <div>
                            <p
                                class="text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                            >
                                {{
                                    health.total_steps > 0
                                        ? formatNumber(health.total_steps)
                                        : '—'
                                }}
                            </p>
                            <p
                                class="font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                            >
                                {{
                                    health.avg_daily_steps !== null
                                        ? `${formatNumber(Math.round(health.avg_daily_steps))} / day`
                                        : 'Total steps'
                                }}
                            </p>
                        </div>

                        <div
                            v-if="recovery.steps.biggest_day_steps"
                            class="text-right font-mono text-[10px] tabular-nums"
                        >
                            <span class="text-zinc-400 dark:text-zinc-500">
                                Biggest day
                            </span>
                            <p
                                class="font-semibold text-zinc-800 dark:text-zinc-200"
                            >
                                {{
                                    formatNumber(
                                        recovery.steps.biggest_day_steps,
                                    )
                                }}
                                <span
                                    v-if="recovery.steps.biggest_day_date"
                                    class="font-normal text-zinc-400 dark:text-zinc-500"
                                >
                                    ·
                                    {{
                                        formatShortDate(
                                            recovery.steps.biggest_day_date,
                                        )
                                    }}
                                </span>
                            </p>
                        </div>
                    </div>

                    <div v-if="hasStepTiers" class="mt-3">
                        <div
                            class="flex h-2 w-full overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
                        >
                            <div
                                v-for="tier in stepTiers"
                                :key="tier.key"
                                :class="[
                                    'h-full transition-all',
                                    tier.colorClass,
                                ]"
                                :style="{
                                    width: `${tier.pct}%`,
                                    minWidth: tier.pct > 0 ? '3px' : '0px',
                                }"
                                :title="`${tier.label}: ${tier.pct.toFixed(0)}%`"
                            />
                        </div>

                        <div
                            class="mt-2 grid grid-cols-4 gap-1 font-mono text-[10px] tabular-nums"
                        >
                            <div
                                v-for="tier in stepTiers"
                                :key="tier.key"
                                class="flex items-center gap-1"
                            >
                                <span
                                    :class="[
                                        'size-1.5 shrink-0 rounded-full',
                                        tier.colorClass,
                                    ]"
                                />
                                <span
                                    class="truncate text-zinc-500 dark:text-zinc-400"
                                >
                                    {{ tier.label }}
                                </span>
                                <span
                                    class="font-semibold text-zinc-700 dark:text-zinc-200"
                                >
                                    {{ tier.pct.toFixed(0) }}%
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    :class="[
                        'grid flex-1 gap-2.5',
                        vitalCards.length === 4 ? 'grid-cols-2' : 'grid-cols-3',
                    ]"
                >
                    <div
                        v-for="vital in vitalCards"
                        :key="vital.key"
                        class="flex flex-col justify-between rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-3.5 dark:border-zinc-800/80 dark:bg-zinc-900/40"
                    >
                        <div class="flex items-center justify-between gap-1">
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                {{ vital.label }}
                            </span>
                            <component
                                :is="vital.icon"
                                :class="['size-3.5 shrink-0', vital.iconClass]"
                            />
                        </div>
                        <div class="mt-2">
                            <p
                                class="text-lg font-bold text-zinc-950 tabular-nums dark:text-white"
                            >
                                {{ vital.value }}
                                <span
                                    v-if="vital.unit"
                                    class="font-mono text-[10px] font-medium text-zinc-500 dark:text-zinc-400"
                                >
                                    {{ vital.unit }}
                                </span>
                            </p>
                            <p
                                v-if="vital.subtext"
                                class="mt-0.5 truncate font-mono text-[10px] text-zinc-400 capitalize dark:text-zinc-500"
                            >
                                {{ vital.subtext }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>
