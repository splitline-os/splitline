<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CalendarCheck,
    Clock,
    Flame,
    Moon,
    Repeat,
    Sunrise,
    Timer,
} from '@lucide/vue';
import type { EChartsOption } from 'echarts';
import { computed } from 'vue';
import ActivityCalendarHeatmap from '@/components/charts/ActivityCalendarHeatmap.vue';
import {
    type AnnualActivitySummaryPayload,
    SPORT_METRIC_OPTIONS,
} from '@/components/charts/annualSummaryTypes';
import BaseChart from '@/components/charts/BaseChart.vue';
import { useChartTheme } from '@/composables/useChartTheme';
import {
    formatDurationHuman,
    formatHoursCompact,
    formatNumber,
    formatShortDate,
} from '@/lib/format';
import { resolvePeakConsistencyMonth } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import { show as showActivity } from '@/routes/activities';
import type {
    RecapActivityHighlight,
    RecapConsistency,
    RecapMonthlyBucket,
    RecapPerspective,
    RecapRhythm,
    RecapTotals,
} from '@/types/recap';

const props = defineProps<{
    selectedYear: number;
    totals: RecapTotals;
    insights: RecapPerspective;
    consistency: RecapConsistency;
    monthly: RecapMonthlyBucket[];
    rhythm: RecapRhythm;
    longestDurationActivity: RecapActivityHighlight | null;
    annualSummary: AnnualActivitySummaryPayload;
}>();

const theme = useChartTheme();
const { formatDistanceCompact } = useUnits();

const RING_RADIUS = 27;
const RING_CIRCUMFERENCE = 2 * Math.PI * RING_RADIUS;

const peakConsistencyMonth = computed<number | null>(() =>
    resolvePeakConsistencyMonth(props.monthly),
);

function monthRingOffset(bucket: RecapMonthlyBucket): number {
    if (bucket.active_days <= 0 || bucket.days_in_month <= 0) {
        return RING_CIRCUMFERENCE;
    }

    const ratio = Math.min(
        1,
        Math.max(0, bucket.active_days / bucket.days_in_month),
    );

    return RING_CIRCUMFERENCE * (1 - ratio);
}

function monthSubCaption(bucket: RecapMonthlyBucket): string {
    if (bucket.distance_meters > 0) {
        return formatDistanceCompact(bucket.distance_meters, 0);
    }

    if (bucket.duration_seconds > 0) {
        return formatDurationHuman(bucket.duration_seconds);
    }

    return '—';
}

function monthTooltip(bucket: RecapMonthlyBucket): string {
    const pct =
        bucket.days_in_month > 0
            ? Math.round((bucket.active_days / bucket.days_in_month) * 100)
            : 0;
    const parts = [
        `${bucket.full_label} ${props.selectedYear}`,
        `${bucket.active_days}/${bucket.days_in_month} active days (${pct}%)`,
    ];

    if (bucket.activities > 0) {
        parts.push(
            `${bucket.activities} ${bucket.activities === 1 ? 'activity' : 'activities'}`,
        );
    }

    if (bucket.distance_meters > 0) {
        parts.push(formatDistanceCompact(bucket.distance_meters, 1));
    }

    if (bucket.duration_seconds > 0) {
        parts.push(formatDurationHuman(bucket.duration_seconds));
    }

    return parts.join(' · ');
}

const maxWeekdayCount = computed<number>(() =>
    Math.max(0, ...props.rhythm.weekdays.map((d) => d.count)),
);

const maxDurationBucketCount = computed<number>(() =>
    Math.max(0, ...props.rhythm.duration_buckets.map((b) => b.count)),
);

const hourlyChartOption = computed<EChartsOption>(() => {
    const buckets = props.rhythm.hourly;
    const strokeColor = '#10b981';

    return {
        animationDuration: 450,
        grid: {
            top: 14,
            right: 10,
            bottom: 10,
            left: 8,
            containLabel: true,
        },
        tooltip: {
            trigger: 'axis',
            axisPointer: {
                type: 'line',
                lineStyle: {
                    color: theme.isDark.value
                        ? 'rgba(16, 185, 129, 0.45)'
                        : 'rgba(16, 185, 129, 0.55)',
                    type: 'dashed',
                },
            },
            formatter: (params: unknown) => {
                const list = theme.normalizeTooltipParams<{
                    dataIndex?: number;
                }>(params);
                const idx = list[0]?.dataIndex ?? 0;
                const bucket = buckets[idx];

                if (!bucket) {
                    return '';
                }

                const startHour = String(bucket.hour).padStart(2, '0');
                const nextHour = String((bucket.hour + 1) % 24).padStart(
                    2,
                    '0',
                );

                return [
                    `<div style="font-weight:600;margin-bottom:3px;">${startHour}:00-${nextHour}:00</div>`,
                    `<div>${formatNumber(bucket.count)} ${bucket.count === 1 ? 'session' : 'sessions'}</div>`,
                    bucket.duration_seconds > 0
                        ? `<div style="opacity:0.75;font-size:11px;margin-top:2px;">${formatDurationHuman(bucket.duration_seconds)} total</div>`
                        : '',
                ].join('');
            },
        },
        xAxis: {
            type: 'category',
            boundaryGap: false,
            data: buckets.map((b) => b.label),
            axisLine: { show: false },
            axisTick: { show: false },
            axisLabel: {
                ...theme.axisLabelStyle({ fontSize: 10 }),
                interval: (index: number) => index % 3 === 0 || index === 23,
            },
        },
        yAxis: {
            type: 'value',
            minInterval: 1,
            splitNumber: 3,
            axisLine: { show: false },
            axisTick: { show: false },
            splitLine: theme.splitLineStyle({ type: 'dashed' }),
            axisLabel: theme.axisLabelStyle({ fontSize: 10 }),
        },
        series: [
            {
                type: 'line',
                smooth: 0.4,
                showSymbol: false,
                symbolSize: 6,
                data: buckets.map((b) => b.count),
                lineStyle: {
                    color: strokeColor,
                    width: 2,
                },
                itemStyle: {
                    color: strokeColor,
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
                                color: theme.isDark.value
                                    ? 'rgba(16, 185, 129, 0.32)'
                                    : 'rgba(16, 185, 129, 0.24)',
                            },
                            {
                                offset: 1,
                                color: 'rgba(16, 185, 129, 0.01)',
                            },
                        ],
                    },
                },
            },
        ],
    };
});
</script>

<template>
    <section class="space-y-4">
        <div
            class="rounded-xl border border-zinc-200/90 bg-white p-5 dark:border-zinc-800/80 dark:bg-[#141417]"
        >
            <div
                class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between"
            >
                <h2
                    class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Monthly Active Days
                </h2>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 font-mono text-[11px] font-semibold text-emerald-700 tabular-nums dark:text-emerald-300"
                    >
                        <CalendarCheck class="size-3.5 shrink-0" />
                        <span>
                            {{ formatNumber(totals.active_days) }} /
                            {{ formatNumber(insights.days_in_scope) }}
                            days ·
                            {{ insights.active_day_pct.toFixed(0) }}%
                        </span>
                    </span>

                    <span
                        class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200/90 bg-[#f7f7f5] px-2.5 py-1 font-mono text-[11px] font-medium text-zinc-700 tabular-nums dark:border-zinc-800 dark:bg-zinc-900/70 dark:text-zinc-200"
                    >
                        <Flame class="size-3.5 shrink-0 text-orange-500" />
                        <span>
                            {{ consistency.longest_daily_streak.days }}d streak
                        </span>
                        <span
                            v-if="
                                consistency.longest_daily_streak.start_date &&
                                consistency.longest_daily_streak.end_date
                            "
                            class="text-[10px] text-zinc-400 dark:text-zinc-500"
                        >
                            ({{
                                formatShortDate(
                                    consistency.longest_daily_streak.start_date,
                                )
                            }}
                            -
                            {{
                                formatShortDate(
                                    consistency.longest_daily_streak.end_date,
                                )
                            }})
                        </span>
                    </span>

                    <span
                        class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200/90 bg-[#f7f7f5] px-2.5 py-1 font-mono text-[11px] font-medium text-zinc-700 tabular-nums dark:border-zinc-800 dark:bg-zinc-900/70 dark:text-zinc-200"
                    >
                        <Repeat class="size-3.5 shrink-0 text-sky-500" />
                        <span>
                            {{ consistency.longest_weekly_streak.weeks }}w
                            weekly streak
                        </span>
                    </span>
                </div>
            </div>

            <div
                class="mt-5 grid grid-cols-3 gap-2.5 sm:grid-cols-4 md:grid-cols-6 xl:grid-cols-12"
            >
                <div
                    v-for="bucket in monthly"
                    :key="bucket.month"
                    :title="monthTooltip(bucket)"
                    :class="[
                        'flex flex-col items-center rounded-xl border px-2 py-3 transition-colors',
                        peakConsistencyMonth === bucket.month
                            ? 'border-emerald-500/40 bg-emerald-500/[0.05] dark:border-emerald-500/35 dark:bg-emerald-500/[0.08]'
                            : bucket.active_days > 0
                              ? 'border-zinc-200/80 bg-[#f7f7f5]/60 dark:border-zinc-800/80 dark:bg-zinc-900/40'
                              : 'border-zinc-200/50 bg-zinc-50/40 opacity-70 dark:border-zinc-800/50 dark:bg-zinc-900/20',
                    ]"
                >
                    <div
                        class="relative flex size-[68px] items-center justify-center"
                    >
                        <svg
                            viewBox="0 0 68 68"
                            class="size-full"
                            aria-hidden="true"
                        >
                            <circle
                                cx="34"
                                cy="34"
                                :r="RING_RADIUS"
                                fill="none"
                                stroke-width="5"
                                :class="
                                    bucket.active_days > 0
                                        ? 'stroke-zinc-200/90 dark:stroke-zinc-800'
                                        : 'stroke-zinc-200/60 dark:stroke-zinc-800/60'
                                "
                            />
                            <circle
                                v-if="bucket.active_days > 0"
                                cx="34"
                                cy="34"
                                :r="RING_RADIUS"
                                fill="none"
                                stroke-width="5"
                                stroke-linecap="round"
                                :stroke-dasharray="RING_CIRCUMFERENCE"
                                :stroke-dashoffset="monthRingOffset(bucket)"
                                transform="rotate(-90 34 34)"
                                :class="
                                    peakConsistencyMonth === bucket.month
                                        ? 'stroke-emerald-500 dark:stroke-emerald-400'
                                        : 'stroke-emerald-500/55 dark:stroke-emerald-400/50'
                                "
                            />
                        </svg>

                        <div
                            class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center"
                        >
                            <span
                                :class="[
                                    'font-mono text-[9px] font-semibold tracking-wider uppercase',
                                    peakConsistencyMonth === bucket.month
                                        ? 'text-emerald-600 dark:text-emerald-400'
                                        : 'text-zinc-400 dark:text-zinc-500',
                                ]"
                            >
                                {{ bucket.label }}
                            </span>
                            <span
                                :class="[
                                    'mt-0.5 text-base leading-none font-bold tabular-nums',
                                    bucket.active_days > 0
                                        ? 'text-zinc-950 dark:text-white'
                                        : 'text-zinc-300 dark:text-zinc-700',
                                ]"
                            >
                                {{ bucket.active_days }}
                            </span>
                        </div>
                    </div>

                    <span
                        class="mt-2 max-w-full truncate font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                    >
                        {{ monthSubCaption(bucket) }}
                    </span>
                </div>
            </div>
        </div>

        <div class="grid gap-4 xl:grid-cols-12">
            <div
                class="flex flex-col justify-between rounded-xl border border-zinc-200/90 bg-white p-5 xl:col-span-7 dark:border-zinc-800/80 dark:bg-[#141417]"
            >
                <div>
                    <div
                        class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
                    >
                        <div>
                            <h3
                                class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Training Rhythm
                            </h3>
                            <p
                                v-if="
                                    consistency.busiest_weekday ||
                                    consistency.favorite_time_of_day
                                "
                                class="mt-0.5 text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                            >
                                <template v-if="consistency.busiest_weekday">
                                    {{ consistency.busiest_weekday.day }}
                                </template>
                                <span
                                    v-if="consistency.favorite_time_of_day"
                                    class="font-normal text-zinc-500 dark:text-zinc-400"
                                >
                                    <template v-if="consistency.busiest_weekday"
                                        >·
                                    </template>
                                    {{ consistency.favorite_time_of_day.label }}
                                </span>
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                class="inline-flex items-center gap-1 rounded-full border border-zinc-200/80 bg-[#f7f7f5] px-2.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:border-zinc-800 dark:bg-zinc-900/70 dark:text-zinc-300"
                            >
                                <Sunrise class="size-3 text-amber-500" />
                                {{ formatNumber(rhythm.early_sessions_count) }}
                                04:00-07:00
                            </span>
                            <span
                                class="inline-flex items-center gap-1 rounded-full border border-zinc-200/80 bg-[#f7f7f5] px-2.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:border-zinc-800 dark:bg-zinc-900/70 dark:text-zinc-300"
                            >
                                <Moon class="size-3 text-indigo-400" />
                                {{
                                    formatNumber(rhythm.evening_sessions_count)
                                }}
                                after 19:00
                            </span>
                        </div>
                    </div>

                    <div class="mt-3">
                        <BaseChart
                            :option="hourlyChartOption"
                            :height="168"
                            aria-label="24-hour activity start time distribution"
                        />
                    </div>
                </div>

                <div
                    class="mt-4 border-t border-zinc-100 pt-4 dark:border-zinc-800/80"
                >
                    <div class="mb-2.5 flex items-center justify-between">
                        <span
                            class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Sessions by Weekday
                        </span>
                        <span
                            v-if="consistency.busiest_weekday"
                            class="font-mono text-[10px] text-emerald-600 tabular-nums dark:text-emerald-400"
                        >
                            Peak:
                            {{ consistency.busiest_weekday.day }} ({{
                                consistency.busiest_weekday.share_pct.toFixed(
                                    0,
                                )
                            }}%)
                        </span>
                    </div>

                    <div class="grid grid-cols-7 gap-1.5 sm:gap-2">
                        <div
                            v-for="day in rhythm.weekdays"
                            :key="day.iso_day"
                            :title="`${day.label}: ${day.count} ${day.count === 1 ? 'session' : 'sessions'} · ${formatDurationHuman(day.duration_seconds)}`"
                            :class="[
                                'flex flex-col items-center rounded-lg border px-1.5 py-2 transition-colors',
                                maxWeekdayCount > 0 &&
                                day.count === maxWeekdayCount
                                    ? 'border-emerald-500/35 bg-emerald-500/[0.06] dark:border-emerald-500/30 dark:bg-emerald-500/[0.09]'
                                    : 'border-zinc-200/70 bg-[#f7f7f5]/60 dark:border-zinc-800/70 dark:bg-zinc-900/40',
                            ]"
                        >
                            <div
                                class="flex h-11 w-full items-end justify-center px-1"
                            >
                                <div
                                    :class="[
                                        'w-full max-w-6 rounded-t-sm transition-all',
                                        maxWeekdayCount > 0 &&
                                        day.count === maxWeekdayCount
                                            ? 'bg-emerald-500 dark:bg-emerald-400'
                                            : day.count > 0
                                              ? 'bg-zinc-400/70 dark:bg-zinc-600'
                                              : 'bg-zinc-200/70 dark:bg-zinc-800',
                                    ]"
                                    :style="{
                                        height:
                                            maxWeekdayCount > 0 && day.count > 0
                                                ? `${Math.max(12, Math.round((day.count / maxWeekdayCount) * 100))}%`
                                                : '4px',
                                    }"
                                />
                            </div>

                            <span
                                :class="[
                                    'mt-1.5 font-mono text-[10px] font-semibold',
                                    maxWeekdayCount > 0 &&
                                    day.count === maxWeekdayCount
                                        ? 'text-emerald-700 dark:text-emerald-300'
                                        : 'text-zinc-600 dark:text-zinc-300',
                                ]"
                            >
                                {{ day.short_label }}
                            </span>
                            <span
                                class="font-mono text-[10px] font-bold text-zinc-900 tabular-nums dark:text-zinc-100"
                            >
                                {{ day.count }}
                            </span>
                            <span
                                class="font-mono text-[9px] text-zinc-400 tabular-nums dark:text-zinc-500"
                            >
                                {{ formatHoursCompact(day.duration_seconds) }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div
                class="flex flex-col justify-between rounded-xl border border-zinc-200/90 bg-white p-5 xl:col-span-5 dark:border-zinc-800/80 dark:bg-[#141417]"
            >
                <div>
                    <div class="flex items-center justify-between gap-2">
                        <h3
                            class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Session Duration
                        </h3>
                        <Timer class="size-4 shrink-0 text-sky-500" />
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-2.5">
                        <div
                            class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-3 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                        >
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Median
                            </span>
                            <p
                                class="mt-1 text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                            >
                                {{
                                    formatDurationHuman(
                                        rhythm.median_duration_seconds,
                                    )
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-3 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                        >
                            <span
                                class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                Average
                            </span>
                            <p
                                class="mt-1 text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                            >
                                {{
                                    formatDurationHuman(
                                        rhythm.avg_duration_seconds,
                                    )
                                }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-5 space-y-3">
                        <div
                            v-for="bucket in rhythm.duration_buckets"
                            :key="bucket.key"
                            class="space-y-1.5"
                        >
                            <div
                                class="flex items-center justify-between gap-2 text-xs"
                            >
                                <div class="flex min-w-0 items-center gap-2">
                                    <span
                                        :class="[
                                            'font-mono text-xs font-semibold tabular-nums',
                                            maxDurationBucketCount > 0 &&
                                            bucket.count ===
                                                maxDurationBucketCount
                                                ? 'text-emerald-700 dark:text-emerald-300'
                                                : 'text-zinc-800 dark:text-zinc-200',
                                        ]"
                                    >
                                        {{ bucket.label }}
                                    </span>
                                    <span
                                        v-if="
                                            maxDurationBucketCount > 0 &&
                                            bucket.count ===
                                                maxDurationBucketCount
                                        "
                                        class="rounded-sm bg-emerald-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-emerald-700 uppercase dark:text-emerald-300"
                                    >
                                        Most common
                                    </span>
                                </div>

                                <div
                                    class="flex shrink-0 items-center gap-2 font-mono text-[11px] tabular-nums"
                                >
                                    <span
                                        class="text-zinc-500 dark:text-zinc-400"
                                    >
                                        {{ formatNumber(bucket.count) }}
                                    </span>
                                    <span
                                        :class="[
                                            'w-9 text-right font-semibold',
                                            maxDurationBucketCount > 0 &&
                                            bucket.count ===
                                                maxDurationBucketCount
                                                ? 'text-emerald-700 dark:text-emerald-300'
                                                : 'text-zinc-700 dark:text-zinc-200',
                                        ]"
                                    >
                                        {{ bucket.share_pct.toFixed(0) }}%
                                    </span>
                                </div>
                            </div>

                            <div
                                class="h-2 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800/80"
                            >
                                <div
                                    :class="[
                                        'h-full rounded-full transition-all',
                                        maxDurationBucketCount > 0 &&
                                        bucket.count === maxDurationBucketCount
                                            ? 'bg-emerald-500 dark:bg-emerald-400'
                                            : 'bg-sky-500/65 dark:bg-sky-400/60',
                                    ]"
                                    :style="{
                                        width:
                                            bucket.count > 0
                                                ? `${Math.min(100, Math.max(3, bucket.share_pct))}%`
                                                : '0%',
                                    }"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="longestDurationActivity"
                    class="mt-5 border-t border-zinc-100 pt-3.5 dark:border-zinc-800/80"
                >
                    <Link
                        :href="showActivity.url(longestDurationActivity.id)"
                        prefetch
                        class="group flex items-center justify-between gap-2 rounded-lg border border-zinc-200/80 bg-[#f7f7f5]/70 px-3 py-2.5 transition-colors hover:border-emerald-500/40 hover:bg-white dark:border-zinc-800/80 dark:bg-zinc-900/50 dark:hover:border-emerald-500/40 dark:hover:bg-zinc-900"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <Clock
                                class="size-3.5 shrink-0 text-zinc-400 group-hover:text-emerald-500"
                            />
                            <div class="min-w-0">
                                <span
                                    class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                                >
                                    Longest session
                                </span>
                                <p
                                    class="truncate text-xs font-medium text-zinc-900 dark:text-zinc-100"
                                >
                                    <span
                                        class="font-mono font-semibold tabular-nums"
                                    >
                                        {{
                                            formatDurationHuman(
                                                longestDurationActivity.duration_seconds,
                                            )
                                        }}
                                    </span>
                                    ·
                                    {{ longestDurationActivity.name }}
                                </p>
                            </div>
                        </div>

                        <ArrowUpRight
                            class="size-3.5 shrink-0 text-zinc-400 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:text-emerald-500"
                        />
                    </Link>
                </div>
            </div>
        </div>

        <ActivityCalendarHeatmap
            v-if="annualSummary.daily.length > 0"
            :summary="annualSummary"
            :selected-years="[selectedYear]"
            :metric-options="SPORT_METRIC_OPTIONS"
            default-metric="distance"
        />
    </section>
</template>
