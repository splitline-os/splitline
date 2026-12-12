<script setup lang="ts">
import { computed } from 'vue';
import {
    buildSportMixSegments,
    type Box,
    type CardAspectPreset,
    type CardFrameMetrics,
    type CardPalette,
    type CardThemePreset,
    FONT_MONO,
    FONT_SANS,
    formatCardDistance,
} from '@/components/recap/share/cardTheme';
import {
    formatDurationHuman,
    formatHoursCompact,
    formatNumber,
} from '@/lib/format';
import { buildPerspectiveHighlights, formatDeltaPct } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import type { AnnualRecapPageProps } from '@/types/recap';

const props = defineProps<{
    recap: AnnualRecapPageProps;
    aspect: CardAspectPreset;
    themePreset: CardThemePreset;
    palette: CardPalette;
    frame: CardFrameMetrics;
    primaryAccent: string;
    showYoy: boolean;
    showHighlights: boolean;
    customLabel: string;
}>();

const { formatDistance, formatDistanceCompact, formatElevation } = useUnits();

interface OverviewLayout {
    titleY: number;
    titleSize: number;
    subtitleY: number;
    curveBox: Box;
    kpiY: number;
    kpiCols: number;
    kpiValSize: number;
    ribbonY: number;
    highlightsY: number;
}

const LAYOUTS: Record<CardAspectPreset, OverviewLayout> = {
    portrait: {
        titleY: 236,
        titleSize: 120,
        subtitleY: 280,
        curveBox: { x: 64, y: 332, w: 952, h: 310 },
        kpiY: 716,
        kpiCols: 2,
        kpiValSize: 56,
        ribbonY: 1054,
        highlightsY: 1170,
    },
    story: {
        titleY: 320,
        titleSize: 136,
        subtitleY: 374,
        curveBox: { x: 64, y: 452, w: 952, h: 420 },
        kpiY: 960,
        kpiCols: 2,
        kpiValSize: 64,
        ribbonY: 1396,
        highlightsY: 1546,
    },
    landscape: {
        titleY: 210,
        titleSize: 104,
        subtitleY: 252,
        curveBox: { x: 560, y: 108, w: 588, h: 204 },
        kpiY: 356,
        kpiCols: 4,
        kpiValSize: 38,
        ribbonY: 492,
        highlightsY: 538,
    },
};

const layout = computed<OverviewLayout>(() => LAYOUTS[props.aspect]);

const subtitle = computed<string>(() => {
    const sportCount = props.recap.sport_breakdown.length;
    const base = `${formatNumber(props.recap.totals.active_days, 0)} active days · ${sportCount} ${sportCount === 1 ? 'sport' : 'sports'}`;

    return props.customLabel ? `${props.customLabel} · ${base}` : base;
});

function buildSmoothPath(points: Array<{ x: number; y: number }>): string {
    if (points.length === 0) {
        return '';
    }

    if (points.length === 1) {
        return `M${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
    }

    let d = `M${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;

    for (let i = 0; i < points.length - 1; i++) {
        const p0 = points[Math.max(0, i - 1)];
        const p1 = points[i];
        const p2 = points[i + 1];
        const p3 = points[Math.min(points.length - 1, i + 2)];

        const cp1x = p1.x + (p2.x - p0.x) / 6;
        const cp1y = p1.y + (p2.y - p0.y) / 6;
        const cp2x = p2.x - (p3.x - p1.x) / 6;
        const cp2y = p2.y - (p3.y - p1.y) / 6;

        d += ` C${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
    }

    return d;
}

const weeklyChart = computed(() => {
    const weeks = props.recap.weekly;
    const box = layout.value.curveBox;
    const padLeft = 14;
    const padRight = 14;
    const padTop = 52;
    const padBottom = 34;
    const innerW = box.w - padLeft - padRight;
    const innerH = box.h - padTop - padBottom;
    const baseY = box.y + padTop + innerH;

    if (weeks.length === 0) {
        return null;
    }

    const useDistance = props.recap.totals.distance_meters > 0;
    const currentValues = weeks.map((w) =>
        w.is_future
            ? null
            : useDistance
              ? w.distance_meters
              : w.duration_seconds,
    );
    const prevValues = weeks.map((w) =>
        useDistance ? w.prev_distance_meters : w.prev_duration_seconds,
    );

    const hasPrev = props.showYoy && prevValues.some((v) => v > 0);

    let maxVal = 0;

    for (const v of currentValues) {
        if (v !== null && v > maxVal) {
            maxVal = v;
        }
    }

    if (hasPrev) {
        for (const v of prevValues) {
            if (v > maxVal) {
                maxVal = v;
            }
        }
    }

    if (maxVal <= 0) {
        maxVal = 1;
    }

    const totalSlots = Math.max(1, weeks.length - 1);
    const xAt = (idx: number) => box.x + padLeft + (idx / totalSlots) * innerW;
    const yAt = (val: number) =>
        box.y + padTop + innerH - (Math.max(0, val) / maxVal) * innerH;

    const activePts: Array<{ x: number; y: number; idx: number; val: number }> =
        [];

    for (let i = 0; i < weeks.length; i++) {
        const val = currentValues[i];

        if (val !== null) {
            activePts.push({ x: xAt(i), y: yAt(val), idx: i, val });
        }
    }

    if (activePts.length === 0) {
        return null;
    }

    const lineD = activePts.length >= 2 ? buildSmoothPath(activePts) : null;
    const areaD =
        lineD !== null
            ? `${lineD} L${activePts[activePts.length - 1].x.toFixed(1)} ${baseY.toFixed(1)} L${activePts[0].x.toFixed(1)} ${baseY.toFixed(1)} Z`
            : null;

    const ghostD = hasPrev
        ? buildSmoothPath(prevValues.map((v, i) => ({ x: xAt(i), y: yAt(v) })))
        : null;

    let peak = activePts[0];

    for (const pt of activePts) {
        if (pt.val > peak.val) {
            peak = pt;
        }
    }

    const peakWeek = weeks[peak.idx];
    const peakValueLabel = useDistance
        ? formatDistanceCompact(peak.val, peak.val >= 100000 ? 0 : 1)
        : formatDurationHuman(peak.val);
    const peakText = `PEAK · ${peakWeek.label.toUpperCase()} · ${peakValueLabel}`;

    const peakLabelAnchor: 'start' | 'middle' | 'end' =
        peak.x < box.x + box.w * 0.28
            ? 'start'
            : peak.x > box.x + box.w * 0.72
              ? 'end'
              : 'middle';
    const peakLabelX =
        peakLabelAnchor === 'start'
            ? Math.max(box.x + padLeft, peak.x - 4)
            : peakLabelAnchor === 'end'
              ? Math.min(box.x + box.w - padRight, peak.x + 4)
              : peak.x;

    const quarterTicks = [
        { label: 'JAN', x: xAt(0) },
        { label: 'APR', x: xAt(Math.floor(weeks.length * 0.25)) },
        { label: 'JUL', x: xAt(Math.floor(weeks.length * 0.5)) },
        { label: 'OCT', x: xAt(Math.floor(weeks.length * 0.75)) },
        { label: 'DEC', x: xAt(weeks.length - 1) },
    ];

    return {
        lineD,
        areaD,
        ghostD,
        baseY,
        midY: box.y + padTop + innerH / 2,
        peak,
        peakText,
        peakLabelX,
        peakLabelAnchor,
        peakLabelY: Math.max(box.y + 30, peak.y - 16),
        quarterTicks,
        metricLabel: useDistance ? 'WEEKLY DISTANCE' : 'WEEKLY DURATION',
    };
});

const kpiCards = computed(() => {
    const totals = props.recap.totals;
    const yoy = props.recap.yoy;
    const cols = layout.value.kpiCols;
    const padX = props.frame.padX;
    const totalW = props.frame.width - padX * 2;
    const colW = totalW / cols;
    const rowH = props.aspect === 'story' ? 196 : 152;

    const raw = [
        {
            label: 'DISTANCE',
            value: formatCardDistance(
                totals.distance_meters,
                formatDistance,
                formatDistanceCompact,
            ),
            pct: props.showYoy ? yoy.distance_pct : null,
        },
        {
            label: 'MOVING TIME',
            value: formatHoursCompact(totals.duration_seconds),
            pct: props.showYoy ? yoy.duration_pct : null,
        },
        {
            label: 'ELEVATION',
            value: formatElevation(totals.elevation_gain),
            pct: props.showYoy ? yoy.elevation_pct : null,
        },
        {
            label: 'ACTIVITIES',
            value: formatNumber(totals.activities, 0),
            pct: props.showYoy ? yoy.activities_pct : null,
        },
    ];

    return raw.map((item, idx) => {
        const col = idx % cols;
        const row = Math.floor(idx / cols);

        return {
            ...item,
            x: padX + col * colW,
            y: layout.value.kpiY + row * rowH,
            deltaText: item.pct !== null ? formatDeltaPct(item.pct) : null,
            positive: (item.pct ?? 0) >= 0,
        };
    });
});

const sportSegments = computed(() =>
    buildSportMixSegments(
        props.recap.sport_breakdown,
        props.frame.padX,
        props.frame.width - props.frame.padX * 2,
        props.themePreset,
        props.primaryAccent,
    ),
);

const top3Sports = computed(() => props.recap.sport_breakdown.slice(0, 3));

const highlightsLine = computed<string>(() =>
    buildPerspectiveHighlights(
        props.recap.totals,
        props.recap.insights,
        props.recap.milestones,
    )
        .slice(0, 4)
        .map((item) => item.label)
        .join('  ·  '),
);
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
            letter-spacing="-4"
        >
            {{ recap.selected_year }}
        </text>
        <text
            :x="frame.padX"
            :y="layout.subtitleY"
            :fill="palette.textSecondary"
            :font-family="FONT_MONO"
            :font-size="aspect === 'landscape' ? 14 : 17"
            font-weight="500"
        >
            {{ subtitle }}
        </text>

        <g v-if="weeklyChart">
            <rect
                :x="layout.curveBox.x"
                :y="layout.curveBox.y"
                :width="layout.curveBox.w"
                :height="layout.curveBox.h"
                rx="18"
                :fill="palette.panelFill"
                :stroke="palette.panelStroke"
                stroke-width="1"
            />
            <text
                :x="layout.curveBox.x + 20"
                :y="layout.curveBox.y + 28"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.6"
            >
                {{ weeklyChart.metricLabel }}
            </text>
            <line
                :x1="layout.curveBox.x + 14"
                :y1="weeklyChart.midY"
                :x2="layout.curveBox.x + layout.curveBox.w - 14"
                :y2="weeklyChart.midY"
                :stroke="palette.hairline"
                stroke-width="1"
                stroke-dasharray="4 4"
            />
            <line
                :x1="layout.curveBox.x + 14"
                :y1="weeklyChart.baseY"
                :x2="layout.curveBox.x + layout.curveBox.w - 14"
                :y2="weeklyChart.baseY"
                :stroke="palette.hairline"
                stroke-width="1"
            />
            <path
                v-if="weeklyChart.ghostD"
                :d="weeklyChart.ghostD"
                fill="none"
                :stroke="palette.ghostStroke"
                stroke-width="1.75"
                stroke-dasharray="6 5"
            />
            <path
                v-if="weeklyChart.areaD"
                :d="weeklyChart.areaD"
                fill="url(#recapWaveGrad)"
            />
            <path
                v-if="weeklyChart.lineD"
                :d="weeklyChart.lineD"
                fill="none"
                :stroke="palette.chartStroke"
                stroke-width="3"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <circle
                :cx="weeklyChart.peak.x"
                :cy="weeklyChart.peak.y"
                r="10"
                :fill="palette.accentSoft"
            />
            <circle
                :cx="weeklyChart.peak.x"
                :cy="weeklyChart.peak.y"
                r="5"
                :fill="palette.chartStroke"
                :stroke="palette.dotInner"
                stroke-width="2"
            />
            <text
                :x="weeklyChart.peakLabelX"
                :y="weeklyChart.peakLabelY"
                :text-anchor="weeklyChart.peakLabelAnchor"
                :fill="palette.textPrimary"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="0.8"
            >
                {{ weeklyChart.peakText }}
            </text>
            <text
                v-for="tick in weeklyChart.quarterTicks"
                :key="tick.label"
                :x="tick.x"
                :y="layout.curveBox.y + layout.curveBox.h - 10"
                :text-anchor="
                    tick.label === 'JAN'
                        ? 'start'
                        : tick.label === 'DEC'
                          ? 'end'
                          : 'middle'
                "
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="10"
                font-weight="600"
                letter-spacing="1.2"
            >
                {{ tick.label }}
            </text>
        </g>

        <g v-for="kpi in kpiCards" :key="kpi.label">
            <text
                :x="kpi.x"
                :y="kpi.y"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="12"
                font-weight="600"
                letter-spacing="1.8"
            >
                {{ kpi.label }}
            </text>
            <text
                :x="kpi.x"
                :y="kpi.y + (aspect === 'landscape' ? 46 : 64)"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="layout.kpiValSize"
                font-weight="800"
                letter-spacing="-1.5"
            >
                {{ kpi.value }}
            </text>
            <g v-if="kpi.deltaText">
                <rect
                    :x="kpi.x"
                    :y="kpi.y + (aspect === 'landscape' ? 58 : 78)"
                    width="92"
                    height="24"
                    rx="12"
                    :fill="
                        kpi.positive ? palette.deltaPosBg : palette.deltaNegBg
                    "
                />
                <text
                    :x="kpi.x + 46"
                    :y="kpi.y + (aspect === 'landscape' ? 74 : 94)"
                    text-anchor="middle"
                    :fill="
                        kpi.positive
                            ? palette.deltaPosText
                            : palette.deltaNegText
                    "
                    :font-family="FONT_MONO"
                    font-size="12"
                    font-weight="700"
                >
                    {{ kpi.deltaText }}
                </text>
            </g>
        </g>

        <g v-if="sportSegments.length > 0">
            <rect
                v-for="seg in sportSegments"
                :key="seg.key"
                :x="seg.x"
                :y="layout.ribbonY"
                :width="seg.w"
                height="12"
                rx="6"
                :fill="seg.color"
            />
            <text
                v-if="aspect !== 'landscape'"
                :x="frame.padX"
                :y="layout.ribbonY + 38"
                :fill="palette.textSecondary"
                :font-family="FONT_MONO"
                font-size="13"
                font-weight="600"
            >
                {{
                    top3Sports
                        .map((s) => `${s.label} ${Math.round(s.share_pct)}%`)
                        .join('   ·   ')
                }}
            </text>
        </g>

        <g v-if="showHighlights && highlightsLine">
            <text
                v-if="aspect !== 'landscape'"
                :x="frame.padX"
                :y="layout.highlightsY - 22"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.6"
            >
                HIGHLIGHTS
            </text>
            <text
                :x="frame.padX"
                :y="layout.highlightsY"
                :fill="palette.textSecondary"
                :font-family="FONT_MONO"
                :font-size="aspect === 'landscape' ? 12 : 14"
                font-weight="500"
            >
                {{ highlightsLine }}
            </text>
        </g>
    </g>
</template>
