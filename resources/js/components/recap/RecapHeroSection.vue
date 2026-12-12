<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Activity as ActivityIcon,
    Flame,
    Footprints,
    Mountain,
    Share2,
    Timer,
} from '@lucide/vue';
import type { EChartsOption, SeriesOption } from 'echarts';
import { computed, ref } from 'vue';
import { MONTH_SHORT_NAMES } from '@/components/charts/annualSummaryTypes';
import BaseChart from '@/components/charts/BaseChart.vue';
import RecapDeltaPill from '@/components/recap/RecapDeltaPill.vue';
import { useChartTheme } from '@/composables/useChartTheme';
import {
    formatDurationHuman,
    formatNumber,
    formatShortDate,
} from '@/lib/format';
import { buildPerspectiveHighlights } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import { index as recapIndex } from '@/routes/recap';
import type {
    RecapMetricKey,
    RecapPerspective,
    RecapQuarterChapter,
    RecapTotals,
    RecapWeeklyBucket,
    RecapYoy,
} from '@/types/recap';

const props = defineProps<{
    selectedYear: number;
    availableYears: number[];
    today: string;
    isCurrentYear: boolean;
    hasData: boolean;
    totals: RecapTotals;
    yoy: RecapYoy;
    insights: RecapPerspective;
    weekly: RecapWeeklyBucket[];
    chapters: RecapQuarterChapter[];
}>();

const emit = defineEmits<{
    openShareModal: [];
}>();

const theme = useChartTheme();
const {
    distanceFromMeters,
    distanceUnit,
    elevationFromMeters,
    elevationUnit,
    formatDistanceCompact,
    formatElevation,
} = useUnits();

const waveMetric = ref<RecapMetricKey>('distance');

interface MetricDefinition {
    key: RecapMetricKey;
    label: string;
    accent: string;
    raw: (bucket: RecapWeeklyBucket, previous: boolean) => number;
    toAxisValue: (raw: number) => number;
    formatValue: (raw: number) => string;
    formatAxisTick: (val: number) => string;
}

function formatAxisNumber(val: number): string {
    return Number.isInteger(val) ? formatNumber(val, 0) : formatNumber(val, 1);
}

const METRIC_DEFINITIONS = computed<Record<RecapMetricKey, MetricDefinition>>(
    () => ({
        distance: {
            key: 'distance',
            label: 'Distance',
            accent: '#10b981',
            raw: (b, prev) =>
                prev ? b.prev_distance_meters : b.distance_meters,
            toAxisValue: (raw) => distanceFromMeters(raw),
            formatValue: (raw) => formatDistanceCompact(raw, 1),
            formatAxisTick: (val) =>
                `${formatAxisNumber(val)} ${distanceUnit.value}`,
        },
        duration: {
            key: 'duration',
            label: 'Duration',
            accent: '#0ea5e9',
            raw: (b, prev) =>
                prev ? b.prev_duration_seconds : b.duration_seconds,
            toAxisValue: (raw) => raw / 3600,
            formatValue: (raw) => formatDurationHuman(raw),
            formatAxisTick: (val) => `${formatAxisNumber(val)}h`,
        },
        elevation: {
            key: 'elevation',
            label: 'Elevation',
            accent: '#f59e0b',
            raw: (b, prev) => (prev ? b.prev_elevation_gain : b.elevation_gain),
            toAxisValue: (raw) => elevationFromMeters(raw),
            formatValue: (raw) => formatElevation(raw),
            formatAxisTick: (val) =>
                `${formatAxisNumber(val)} ${elevationUnit.value}`,
        },
        calories: {
            key: 'calories',
            label: 'Calories',
            accent: '#f97316',
            raw: (b, prev) => (prev ? b.prev_calories : b.calories),
            toAxisValue: (raw) => raw,
            formatValue: (raw) => `${formatNumber(Math.round(raw))} kcal`,
            formatAxisTick: (val) => `${formatAxisNumber(val)} kcal`,
        },
        load: {
            key: 'load',
            label: 'Load',
            accent: '#8b5cf6',
            raw: (b, prev) => (prev ? b.prev_training_load : b.training_load),
            toAxisValue: (raw) => raw,
            formatValue: (raw) => `${formatNumber(Math.round(raw))} load`,
            formatAxisTick: (val) => formatAxisNumber(val),
        },
    }),
);

const WAVE_METRICS: Array<{ key: RecapMetricKey; label: string }> = [
    { key: 'distance', label: 'Distance' },
    { key: 'duration', label: 'Duration' },
    { key: 'elevation', label: 'Elevation' },
    { key: 'calories', label: 'Calories' },
    { key: 'load', label: 'Load' },
];

const activeMetricDef = computed<MetricDefinition>(
    () => METRIC_DEFINITIONS.value[waveMetric.value],
);

const selectableYears = computed<number[]>(() => {
    const years = new Set<number>(props.availableYears);
    years.add(props.selectedYear);

    return Array.from(years).sort((a, b) => b - a);
});

const yoyCaption = computed<string>(() =>
    props.yoy.is_ytd_comparison
        ? `vs ${props.yoy.previous_year} YTD`
        : `vs ${props.yoy.previous_year}`,
);

const headlineKpis = computed(() => {
    const weeks = props.insights.weeks_elapsed;

    return [
        {
            key: 'distance',
            label: 'Total Distance',
            icon: Footprints,
            iconClass: 'text-emerald-500',
            value: formatDistanceCompact(props.totals.distance_meters, 1),
            weeklyPace: `${formatDistanceCompact(props.totals.distance_meters / weeks, 1)}/wk`,
            delta: props.yoy.distance_pct,
        },
        {
            key: 'duration',
            label: 'Moving Time',
            icon: Timer,
            iconClass: 'text-sky-500',
            value: formatDurationHuman(props.totals.duration_seconds),
            weeklyPace: `${formatDurationHuman(props.totals.duration_seconds / weeks)}/wk`,
            delta: props.yoy.duration_pct,
        },
        {
            key: 'elevation',
            label: 'Elevation Gain',
            icon: Mountain,
            iconClass: 'text-amber-500',
            value: formatElevation(props.totals.elevation_gain),
            weeklyPace: `${formatElevation(props.totals.elevation_gain / weeks)}/wk`,
            delta: props.yoy.elevation_pct,
        },
        {
            key: 'calories',
            label: 'Calories',
            icon: Flame,
            iconClass: 'text-orange-500',
            value: `${formatNumber(props.totals.calories)} kcal`,
            weeklyPace: `${formatNumber(Math.round(props.totals.calories / weeks))} kcal/wk`,
            delta: props.yoy.calories_pct,
        },
        {
            key: 'activities',
            label: 'Activities',
            icon: ActivityIcon,
            iconClass: 'text-violet-500',
            value: formatNumber(props.totals.activities),
            weeklyPace: `${formatNumber(props.totals.activities / weeks, 1)}/wk`,
            delta: props.yoy.activities_pct,
        },
    ];
});

const perspectivePills = computed(() =>
    buildPerspectiveHighlights(props.totals, props.insights),
);

const hasPreviousWaveData = computed<boolean>(() => {
    const def = activeMetricDef.value;

    return props.weekly.some((bucket) => def.raw(bucket, true) > 0);
});

const peakWeekSummary = computed<{
    index: number;
    bucket: RecapWeeklyBucket;
    axisValue: number;
    formattedValue: string;
} | null>(() => {
    const def = activeMetricDef.value;
    let bestIndex = -1;
    let bestRaw = 0;

    props.weekly.forEach((bucket, index) => {
        if (bucket.is_future) {
            return;
        }

        const raw = def.raw(bucket, false);

        if (raw > bestRaw) {
            bestRaw = raw;
            bestIndex = index;
        }
    });

    if (bestIndex === -1) {
        return null;
    }

    const bucket = props.weekly[bestIndex];

    return {
        index: bestIndex,
        bucket,
        axisValue: def.toAxisValue(bestRaw),
        formattedValue: def.formatValue(bestRaw),
    };
});

const weekAxisMonthTickIndices = computed<Set<number>>(() => {
    const firstSeen = new Set<number>();
    const tickIndices = new Set<number>();

    props.weekly.forEach((bucket, index) => {
        if (!firstSeen.has(bucket.month)) {
            firstSeen.add(bucket.month);
            tickIndices.add(index);
        }
    });

    return tickIndices;
});

const weeklyChartOption = computed<EChartsOption>(() => {
    const def = activeMetricDef.value;
    const accent = def.accent;
    const weekly = props.weekly;
    const peak = peakWeekSummary.value;
    const showPrevious = hasPreviousWaveData.value;
    const tickIndices = weekAxisMonthTickIndices.value;

    const currentValues = weekly.map((bucket) =>
        bucket.is_future ? null : def.toAxisValue(def.raw(bucket, false)),
    );
    const previousValues = weekly.map((bucket) =>
        def.toAxisValue(def.raw(bucket, true)),
    );

    const ghostColor = theme.isDark.value
        ? 'rgba(161, 161, 170, 0.42)'
        : 'rgba(113, 113, 122, 0.38)';
    const cardBg = theme.isDark.value ? '#141417' : '#ffffff';

    const series: SeriesOption[] = [];

    if (showPrevious) {
        series.push({
            name: String(props.yoy.previous_year),
            type: 'line',
            data: previousValues,
            smooth: 0.35,
            showSymbol: false,
            symbol: 'circle',
            symbolSize: 5,
            z: 1,
            lineStyle: {
                color: ghostColor,
                width: 1.5,
                type: 'dashed',
            },
            itemStyle: {
                color: ghostColor,
            },
        });
    }

    series.push({
        name: String(props.selectedYear),
        type: 'line',
        data: currentValues,
        smooth: 0.35,
        showSymbol: false,
        symbol: 'circle',
        symbolSize: 7,
        z: 3,
        lineStyle: {
            color: accent,
            width: 2.25,
        },
        itemStyle: {
            color: accent,
            borderColor: cardBg,
            borderWidth: 2,
        },
        areaStyle: {
            color: {
                type: 'linear',
                x: 0,
                y: 0,
                x2: 0,
                y2: 1,
                colorStops: [
                    {
                        offset: 0,
                        color: `${accent}${theme.isDark.value ? '38' : '2e'}`,
                    },
                    {
                        offset: 1,
                        color: `${accent}00`,
                    },
                ],
            },
        },
        ...(peak
            ? {
                  markPoint: {
                      symbol: 'circle',
                      symbolSize: 9,
                      silent: true,
                      animation: false,
                      itemStyle: {
                          color: accent,
                          borderColor: cardBg,
                          borderWidth: 2,
                      },
                      label: {
                          show: true,
                          position: 'top',
                          distance: 8,
                          align:
                              peak.index < 6
                                  ? 'left'
                                  : peak.index > weekly.length - 7
                                    ? 'right'
                                    : 'center',
                          formatter: () => `Peak: ${peak.formattedValue}`,
                          color: theme.textColor.value,
                          backgroundColor: theme.isDark.value
                              ? 'rgba(24, 24, 27, 0.92)'
                              : 'rgba(255, 255, 255, 0.95)',
                          borderColor: `${accent}55`,
                          borderWidth: 1,
                          borderRadius: 6,
                          padding: [3, 7],
                          fontSize: 10,
                          fontWeight: 600,
                          fontFamily: theme.fontFamilyMono,
                      },
                      data: [
                          {
                              name: 'Peak',
                              coord: [peak.index, peak.axisValue],
                          },
                      ],
                  },
              }
            : {}),
    });

    return {
        animationDuration: 450,
        grid: {
            top: 38,
            right: 16,
            bottom: 14,
            left: 12,
            containLabel: true,
        },
        tooltip: {
            trigger: 'axis',
            axisPointer: {
                type: 'line',
                lineStyle: {
                    color: theme.gridLineColor.value,
                    width: 1,
                    type: 'dashed',
                },
            },
            formatter: (params: unknown) => {
                const list = theme.normalizeTooltipParams<{
                    dataIndex?: number;
                }>(params);
                const idx = list[0]?.dataIndex ?? 0;
                const bucket = weekly[idx];

                if (!bucket) {
                    return '';
                }

                const lines: string[] = [
                    `<div style="font-weight:600;margin-bottom:4px;">Week ${bucket.week_index} · ${bucket.label}</div>`,
                ];

                if (bucket.is_future) {
                    lines.push(
                        `<div style="opacity:0.65;font-size:11px;">${props.selectedYear}: Upcoming</div>`,
                    );
                } else {
                    lines.push(
                        `<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;">` +
                            `<span><span style="display:inline-block;width:7px;height:7px;border-radius:999px;background:${accent};margin-right:6px;"></span>${props.selectedYear}</span>` +
                            `<span style="font-weight:600;">${def.formatValue(def.raw(bucket, false))}</span>` +
                            `</div>`,
                    );
                }

                if (showPrevious) {
                    lines.push(
                        `<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;opacity:0.78;margin-top:2px;">` +
                            `<span><span style="display:inline-block;width:7px;height:2px;background:${ghostColor};margin-right:6px;vertical-align:middle;"></span>${props.yoy.previous_year}</span>` +
                            `<span>${def.formatValue(def.raw(bucket, true))}</span>` +
                            `</div>`,
                    );
                }

                if (!bucket.is_future) {
                    lines.push(
                        `<div style="opacity:0.65;font-size:11px;margin-top:4px;padding-top:4px;border-top:1px solid ${theme.gridLineColor.value};">${bucket.activities} ${bucket.activities === 1 ? 'activity' : 'activities'} · ${formatDurationHuman(bucket.duration_seconds)}</div>`,
                    );
                }

                return lines.join('');
            },
        },
        xAxis: {
            type: 'category',
            boundaryGap: false,
            data: weekly.map((bucket) => bucket.label),
            axisLine: { show: false },
            axisTick: { show: false },
            axisLabel: {
                ...theme.axisLabelStyle({ fontSize: 10 }),
                interval: 0,
                formatter: (_value: string, index: number) => {
                    if (!tickIndices.has(index)) {
                        return '';
                    }

                    const bucket = weekly[index];

                    if (!bucket) {
                        return '';
                    }

                    return MONTH_SHORT_NAMES[bucket.month - 1] ?? '';
                },
            },
        },
        yAxis: {
            type: 'value',
            splitNumber: 4,
            axisLine: { show: false },
            axisTick: { show: false },
            splitLine: theme.splitLineStyle({ type: 'dashed' }),
            axisLabel: {
                ...theme.axisLabelStyle({ fontSize: 10 }),
                formatter: (val: number) => def.formatAxisTick(val),
            },
        },
        series,
    };
});

const maxChapterDuration = computed<number>(() =>
    Math.max(1, ...props.chapters.map((chapter) => chapter.duration_seconds)),
);

function chapterBarWidthPct(durationSeconds: number): number {
    if (durationSeconds <= 0) {
        return 0;
    }

    return Math.min(
        100,
        Math.max(
            6,
            Math.round((durationSeconds / maxChapterDuration.value) * 100),
        ),
    );
}
</script>

<template>
    <section
        class="relative overflow-hidden rounded-xl border border-zinc-200/90 bg-white p-6 sm:p-8 dark:border-zinc-800/80 dark:bg-[#141417]"
    >
        <div
            class="pointer-events-none absolute -top-28 -right-24 size-72 rounded-full bg-emerald-500/8 blur-3xl dark:bg-emerald-500/14"
            aria-hidden="true"
        />

        <div
            class="relative flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between"
        >
            <div class="min-w-0 space-y-2">
                <span
                    v-if="isCurrentYear"
                    class="inline-flex items-center rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-0.5 font-mono text-[10px] font-medium text-emerald-700 dark:text-emerald-300"
                >
                    YTD through {{ formatShortDate(today) }}
                </span>

                <div class="flex flex-wrap items-baseline gap-x-3.5 gap-y-1">
                    <h1
                        class="text-5xl leading-none font-bold tracking-tight text-zinc-950 tabular-nums sm:text-6xl dark:text-white"
                    >
                        {{ selectedYear }}
                    </h1>
                    <span
                        class="text-lg font-medium tracking-tight text-zinc-500 sm:text-xl dark:text-zinc-400"
                    >
                        Year in Sport
                    </span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 lg:justify-end">
                <div
                    class="inline-flex flex-wrap items-center gap-1 rounded-xl border border-zinc-200/90 bg-zinc-50/90 p-1 dark:border-zinc-800 dark:bg-zinc-900/70"
                    role="navigation"
                    aria-label="Select recap year"
                >
                    <Link
                        v-for="year in selectableYears"
                        :key="year"
                        :href="recapIndex.url({ query: { year } })"
                        :class="[
                            'rounded-lg px-3 py-1 font-mono text-xs font-medium tabular-nums transition-colors',
                            year === selectedYear
                                ? 'bg-zinc-900 text-white shadow-xs dark:bg-white dark:text-zinc-950'
                                : 'text-zinc-600 hover:bg-zinc-200/70 hover:text-zinc-950 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100',
                        ]"
                    >
                        {{ year }}
                    </Link>
                </div>

                <button
                    v-if="hasData"
                    type="button"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-emerald-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-500"
                    @click="emit('openShareModal')"
                >
                    <Share2 class="size-3.5" />
                    <span>Share</span>
                </button>
            </div>
        </div>

        <template v-if="hasData">
            <div
                class="relative mt-7 grid grid-cols-1 gap-y-6 border-t border-zinc-200/80 pt-6 sm:grid-cols-2 sm:gap-x-8 lg:grid-cols-5 lg:gap-x-0 lg:gap-y-0 lg:divide-x lg:divide-zinc-200/80 dark:border-zinc-800/80 dark:lg:divide-zinc-800/80"
            >
                <div
                    v-for="kpi in headlineKpis"
                    :key="kpi.key"
                    class="lg:px-5 lg:first:pl-0 lg:last:pr-0"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span
                            class="font-mono text-[10px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            {{ kpi.label }}
                        </span>
                        <component
                            :is="kpi.icon"
                            :class="['size-3.5', kpi.iconClass]"
                        />
                    </div>

                    <p
                        class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 tabular-nums xl:text-3xl dark:text-white"
                    >
                        {{ kpi.value }}
                    </p>

                    <p
                        class="mt-1 font-mono text-xs text-zinc-500 tabular-nums dark:text-zinc-400"
                    >
                        {{ kpi.weeklyPace }}
                    </p>

                    <div class="mt-2.5 flex flex-wrap items-center gap-1.5">
                        <RecapDeltaPill
                            v-if="kpi.delta !== null"
                            :pct="kpi.delta"
                        />
                        <span
                            class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                        >
                            {{
                                kpi.delta !== null
                                    ? yoyCaption
                                    : 'No comparison'
                            }}
                        </span>
                    </div>
                </div>
            </div>

            <div
                v-if="perspectivePills.length > 0"
                class="relative mt-6 flex flex-wrap items-center gap-2 border-t border-zinc-200/75 pt-5 dark:border-zinc-800/75"
            >
                <span
                    v-for="pill in perspectivePills"
                    :key="pill.key"
                    class="inline-flex items-center gap-2 rounded-full border border-zinc-200/80 bg-[#f7f7f5] px-3 py-1 font-mono text-[11px] text-zinc-700 tabular-nums dark:border-zinc-800/80 dark:bg-zinc-900/60 dark:text-zinc-300"
                >
                    <span
                        :class="[
                            'size-1.5 shrink-0 rounded-full',
                            pill.accentClass,
                        ]"
                    />
                    {{ pill.label }}
                </span>
            </div>

            <div
                class="relative mt-7 border-t border-zinc-200/80 pt-6 dark:border-zinc-800/80"
            >
                <div
                    class="mb-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <h2
                                class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Weekly Progression
                            </h2>
                            <span
                                v-if="peakWeekSummary"
                                class="inline-flex items-center rounded-full border border-zinc-200/80 bg-[#f7f7f5] px-2.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:border-zinc-800 dark:bg-zinc-900/70 dark:text-zinc-300"
                            >
                                Peak {{ peakWeekSummary.formattedValue }} ·
                                {{ peakWeekSummary.bucket.label }}
                            </span>
                        </div>

                        <div
                            class="flex flex-wrap items-center gap-3.5 font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                        >
                            <span class="inline-flex items-center gap-1.5">
                                <span
                                    class="h-0.5 w-3.5 rounded-full"
                                    :style="{
                                        backgroundColor: activeMetricDef.accent,
                                    }"
                                />
                                {{ selectedYear }}
                            </span>
                            <span
                                v-if="hasPreviousWaveData"
                                class="inline-flex items-center gap-1.5"
                            >
                                <span
                                    class="h-0 w-3.5 border-t border-dashed border-zinc-400 dark:border-zinc-500"
                                />
                                {{ yoy.previous_year }}
                            </span>
                        </div>
                    </div>

                    <div
                        class="inline-flex items-center gap-1 self-start rounded-lg border border-zinc-200/90 bg-zinc-50 p-0.5 sm:self-auto dark:border-zinc-800 dark:bg-zinc-900/70"
                        role="group"
                        aria-label="Weekly progression metric"
                    >
                        <button
                            v-for="item in WAVE_METRICS"
                            :key="item.key"
                            type="button"
                            :class="[
                                'cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors',
                                waveMetric === item.key
                                    ? 'bg-white text-zinc-950 shadow-xs dark:bg-zinc-800 dark:text-white'
                                    : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100',
                            ]"
                            @click="waveMetric = item.key"
                        >
                            {{ item.label }}
                        </button>
                    </div>
                </div>

                <BaseChart
                    :option="weeklyChartOption"
                    :height="220"
                    :aria-label="`${selectedYear} weekly ${waveMetric} progression`"
                />
            </div>

            <div
                class="relative mt-5 border-t border-zinc-200/80 pt-5 dark:border-zinc-800/80"
            >
                <div class="mb-3">
                    <span
                        class="font-mono text-[10px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Quarterly Totals
                    </span>
                </div>

                <div
                    class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div
                        v-for="chapter in chapters"
                        :key="chapter.quarter"
                        class="flex flex-col justify-between rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-3.5 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                    >
                        <div>
                            <div
                                class="flex items-baseline justify-between gap-2"
                            >
                                <div class="flex items-baseline gap-1.5">
                                    <span
                                        class="font-mono text-xs font-semibold text-zinc-900 dark:text-zinc-100"
                                    >
                                        {{ chapter.label }}
                                    </span>
                                    <span
                                        class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                                    >
                                        {{ chapter.months_label }}
                                    </span>
                                </div>
                                <span
                                    class="font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                                >
                                    {{ formatNumber(chapter.activities) }}
                                    {{
                                        chapter.activities === 1
                                            ? 'activity'
                                            : 'activities'
                                    }}
                                </span>
                            </div>

                            <div
                                class="mt-2 flex flex-wrap items-baseline gap-x-2 gap-y-0.5 tabular-nums"
                            >
                                <span
                                    class="text-base font-bold tracking-tight text-zinc-950 dark:text-white"
                                >
                                    {{
                                        chapter.duration_seconds > 0
                                            ? formatDurationHuman(
                                                  chapter.duration_seconds,
                                              )
                                            : '—'
                                    }}
                                </span>
                                <span
                                    v-if="chapter.distance_meters > 0"
                                    class="font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                                >
                                    {{
                                        formatDistanceCompact(
                                            chapter.distance_meters,
                                            0,
                                        )
                                    }}
                                </span>
                            </div>

                            <div
                                class="mt-2.5 h-1.5 w-full overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
                            >
                                <div
                                    class="h-full rounded-full transition-all"
                                    :style="{
                                        width: `${chapterBarWidthPct(chapter.duration_seconds)}%`,
                                        backgroundColor:
                                            chapter.top_sport_accent ??
                                            '#10b981',
                                    }"
                                />
                            </div>
                        </div>

                        <div
                            class="mt-3 flex items-center justify-between gap-2"
                        >
                            <template v-if="chapter.top_sport_label">
                                <span
                                    class="shrink-0 font-mono text-[9px] tracking-wider text-zinc-400 uppercase dark:text-zinc-500"
                                >
                                    Top sport
                                </span>
                                <span
                                    class="inline-flex min-w-0 items-center gap-1.5 rounded-full border border-zinc-200/80 bg-white px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-700 dark:border-zinc-800 dark:bg-zinc-950/60 dark:text-zinc-300"
                                    :title="`${chapter.top_sport_label}: ${Math.round(chapter.top_sport_share_pct)}% of ${chapter.label} moving time`"
                                >
                                    <span
                                        class="size-1.5 shrink-0 rounded-full"
                                        :style="{
                                            backgroundColor:
                                                chapter.top_sport_accent ??
                                                '#10b981',
                                        }"
                                    />
                                    <span class="truncate">
                                        {{ chapter.top_sport_label }}
                                    </span>
                                    <span
                                        class="shrink-0 text-zinc-400 tabular-nums dark:text-zinc-500"
                                    >
                                        {{
                                            Math.round(
                                                chapter.top_sport_share_pct,
                                            )
                                        }}%
                                    </span>
                                </span>
                            </template>
                            <span
                                v-else
                                class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                            >
                                No activities
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </section>
</template>
