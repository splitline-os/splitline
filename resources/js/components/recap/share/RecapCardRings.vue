<script setup lang="ts">
import { computed } from 'vue';
import { MONTH_SHORT_NAMES } from '@/components/charts/annualSummaryTypes';
import {
    type Box,
    type CardAspectPreset,
    type CardFrameMetrics,
    type CardPalette,
    FONT_MONO,
    FONT_SANS,
    formatCardDistance,
} from '@/components/recap/share/cardTheme';
import { formatHoursCompact, formatNumber } from '@/lib/format';
import { resolvePeakConsistencyMonth } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import type { AnnualRecapPageProps } from '@/types/recap';

const props = defineProps<{
    recap: AnnualRecapPageProps;
    aspect: CardAspectPreset;
    palette: CardPalette;
    frame: CardFrameMetrics;
}>();

const { formatDistance, formatDistanceCompact } = useUnits();

interface RingsLayout {
    titleY: number;
    titleSize: number;
    subtitleY: number;
    cols: number;
    gridBox: Box;
    radius: number;
    strokeW: number;
    summaryX: number;
    summaryY: number;
    summaryCols: number;
    summaryW: number;
}

const LAYOUTS: Record<CardAspectPreset, RingsLayout> = {
    portrait: {
        titleY: 196,
        titleSize: 64,
        subtitleY: 236,
        cols: 4,
        gridBox: { x: 64, y: 288, w: 952, h: 702 },
        radius: 58,
        strokeW: 10,
        summaryX: 64,
        summaryY: 1068,
        summaryCols: 4,
        summaryW: 952,
    },
    story: {
        titleY: 274,
        titleSize: 78,
        subtitleY: 322,
        cols: 3,
        gridBox: { x: 64, y: 392, w: 952, h: 1020 },
        radius: 72,
        strokeW: 12,
        summaryX: 64,
        summaryY: 1528,
        summaryCols: 2,
        summaryW: 952,
    },
    landscape: {
        titleY: 162,
        titleSize: 54,
        subtitleY: 202,
        cols: 4,
        gridBox: { x: 432, y: 98, w: 716, h: 444 },
        radius: 42,
        strokeW: 8,
        summaryX: 52,
        summaryY: 280,
        summaryCols: 2,
        summaryW: 348,
    },
};

const layout = computed<RingsLayout>(() => LAYOUTS[props.aspect]);

const peakMonth = computed<number | null>(() =>
    resolvePeakConsistencyMonth(props.recap.monthly),
);

const monthlyRings = computed(() => {
    const l = layout.value;
    const months = props.recap.monthly;
    const cellW = l.gridBox.w / l.cols;
    const cellH = l.gridBox.h / (12 / l.cols);
    const circumference = 2 * Math.PI * l.radius;

    return Array.from({ length: 12 }, (_, idx) => {
        const found = months.find((m) => m.month === idx + 1);
        const activeDays = found?.active_days ?? 0;
        const daysInMonth = found?.days_in_month ?? 30;
        const col = idx % l.cols;
        const row = Math.floor(idx / l.cols);
        const cx = l.gridBox.x + col * cellW + cellW / 2;
        const cy =
            l.gridBox.y +
            row * cellH +
            cellH / 2 -
            (props.aspect === 'landscape' ? 8 : 12);
        const ratio = Math.min(
            1,
            Math.max(0, daysInMonth > 0 ? activeDays / daysInMonth : 0),
        );

        return {
            month: idx + 1,
            label: (found?.label || MONTH_SHORT_NAMES[idx]).toUpperCase(),
            activeDays,
            cx,
            cy,
            radius: l.radius,
            strokeW: l.strokeW,
            circumference,
            dashOffset: circumference * (1 - ratio),
            isPeak: peakMonth.value === idx + 1,
            labelY:
                cy +
                l.radius +
                (props.aspect === 'landscape'
                    ? 22
                    : props.aspect === 'story'
                      ? 32
                      : 28),
        };
    });
});

const summaryStats = computed(() => {
    const l = layout.value;
    const colW = l.summaryW / l.summaryCols;
    const rowH = props.aspect === 'story' ? 116 : 96;

    const raw = [
        {
            label: 'DAILY STREAK',
            value: `${formatNumber(props.recap.consistency.longest_daily_streak.days, 0)}d`,
        },
        {
            label: 'WEEKLY STREAK',
            value: `${formatNumber(props.recap.consistency.longest_weekly_streak.weeks, 0)}w`,
        },
        {
            label: 'DISTANCE',
            value: formatCardDistance(
                props.recap.totals.distance_meters,
                formatDistance,
                formatDistanceCompact,
            ),
        },
        {
            label: 'MOVING TIME',
            value: formatHoursCompact(props.recap.totals.duration_seconds),
        },
    ];

    return raw.map((stat, idx) => ({
        ...stat,
        x: l.summaryX + (idx % l.summaryCols) * colW,
        y: l.summaryY + Math.floor(idx / l.summaryCols) * rowH,
    }));
});
</script>

<template>
    <g>
        <text
            :x="frame.padX"
            :y="layout.titleY"
            :fill="palette.textPrimary"
            :font-family="FONT_SANS"
            :font-size="layout.titleSize"
            font-weight="800"
            letter-spacing="-2"
        >
            {{ recap.totals.active_days }} Active Days
        </text>
        <text
            :x="frame.padX"
            :y="layout.subtitleY"
            :fill="palette.textSecondary"
            :font-family="FONT_MONO"
            :font-size="aspect === 'landscape' ? 14 : 17"
            font-weight="500"
        >
            {{ Math.round(recap.insights.active_day_pct) }}% of
            {{ recap.insights.days_in_scope }} days ·
            {{ formatNumber(recap.totals.activities, 0) }} activities
        </text>

        <g v-for="ring in monthlyRings" :key="ring.month">
            <circle
                :cx="ring.cx"
                :cy="ring.cy"
                :r="ring.radius"
                fill="none"
                :stroke="palette.ringTrack"
                :stroke-width="ring.strokeW"
            />
            <circle
                v-if="ring.activeDays > 0"
                :cx="ring.cx"
                :cy="ring.cy"
                :r="ring.radius"
                fill="none"
                :stroke="ring.isPeak ? palette.ringPeakFill : palette.ringFill"
                :stroke-width="ring.strokeW"
                stroke-linecap="round"
                :stroke-dasharray="ring.circumference"
                :stroke-dashoffset="ring.dashOffset"
                :transform="`rotate(-90 ${ring.cx} ${ring.cy})`"
            />
            <text
                :x="ring.cx"
                :y="ring.cy + (aspect === 'landscape' ? 7 : 10)"
                text-anchor="middle"
                :fill="
                    ring.activeDays > 0
                        ? palette.textPrimary
                        : palette.textMuted
                "
                :font-family="FONT_SANS"
                :font-size="
                    aspect === 'story' ? 34 : aspect === 'landscape' ? 22 : 28
                "
                font-weight="800"
            >
                {{ ring.activeDays }}
            </text>
            <text
                :x="ring.cx"
                :y="ring.labelY"
                text-anchor="middle"
                :fill="ring.isPeak ? palette.accent : palette.textMuted"
                :font-family="FONT_MONO"
                :font-size="aspect === 'landscape' ? 11 : 13"
                font-weight="700"
                letter-spacing="1.4"
            >
                {{ ring.label }}
            </text>
        </g>

        <line
            v-if="aspect !== 'landscape'"
            :x1="frame.padX"
            :y1="layout.summaryY - 34"
            :x2="frame.width - frame.padX"
            :y2="layout.summaryY - 34"
            :stroke="palette.hairline"
            stroke-width="1"
        />

        <g v-for="stat in summaryStats" :key="stat.label">
            <text
                :x="stat.x"
                :y="stat.y"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.6"
            >
                {{ stat.label }}
            </text>
            <text
                :x="stat.x"
                :y="stat.y + (aspect === 'landscape' ? 36 : 44)"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 30 : 38"
                font-weight="800"
                letter-spacing="-1"
            >
                {{ stat.value }}
            </text>
        </g>
    </g>
</template>
