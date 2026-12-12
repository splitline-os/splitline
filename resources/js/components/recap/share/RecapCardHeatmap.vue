<script setup lang="ts">
import { computed } from 'vue';
import {
    isLeapYear,
    MONTH_SHORT_NAMES,
} from '@/components/charts/annualSummaryTypes';
import {
    type Box,
    type CardAspectPreset,
    type CardFrameMetrics,
    type CardPalette,
    FONT_MONO,
    FONT_SANS,
    formatCardDistance,
    truncateText,
} from '@/components/recap/share/cardTheme';
import {
    formatDurationClock,
    formatHoursCompact,
    formatNumber,
    formatSignedDuration,
} from '@/lib/format';
import { projectCoordinatesToSvg, trimPolylineByMeters } from '@/lib/geo';
import { decodePolyline } from '@/lib/polyline';
import { useUnits } from '@/lib/units';
import type { AnnualRecapPageProps } from '@/types/recap';

const PRIVACY_TRIM_METERS = 500;

const props = defineProps<{
    recap: AnnualRecapPageProps;
    aspect: CardAspectPreset;
    palette: CardPalette;
    frame: CardFrameMetrics;
    primaryAccent: string;
    privacyMode: boolean;
}>();

const { formatDistance, formatDistanceCompact, formatElevation } = useUnits();

const decodedRepeatedRoute = computed<[number, number][]>(() => {
    const encoded =
        props.recap.milestones.most_repeated_route?.encoded_polyline;

    if (!encoded) {
        return [];
    }

    const pts = decodePolyline(encoded);

    return pts.length >= 2 ? pts : [];
});

const activeRoutePoints = computed<[number, number][]>(() => {
    if (decodedRepeatedRoute.value.length < 2) {
        return [];
    }

    return props.privacyMode
        ? trimPolylineByMeters(decodedRepeatedRoute.value, PRIVACY_TRIM_METERS)
        : decodedRepeatedRoute.value;
});

const hasSignatureRoute = computed<boolean>(
    () =>
        Boolean(props.recap.milestones.most_repeated_route) &&
        activeRoutePoints.value.length >= 2,
);

interface HeatmapLayout {
    titleY: number;
    heatmapBox: Box;
    routeBox: Box;
    statsX: number;
    statsY: number;
    statsW: number;
    statsCols: number;
    prsY: number;
    prsW: number;
}

const layout = computed<HeatmapLayout>(() => {
    if (props.aspect === 'story') {
        return {
            titleY: 214,
            heatmapBox: { x: 64, y: 248, w: 952, h: 224 },
            routeBox: { x: 64, y: 520, w: 952, h: 484 },
            statsX: 64,
            statsY: hasSignatureRoute.value ? 1082 : 570,
            statsW: 952,
            statsCols: 2,
            prsY: hasSignatureRoute.value ? 1364 : 880,
            prsW: 952,
        };
    }

    if (props.aspect === 'landscape') {
        return {
            titleY: 100,
            heatmapBox: hasSignatureRoute.value
                ? { x: 52, y: 120, w: 668, h: 158 }
                : { x: 52, y: 120, w: 1096, h: 210 },
            routeBox: { x: 754, y: 112, w: 394, h: 422 },
            statsX: 52,
            statsY: hasSignatureRoute.value ? 318 : 374,
            statsW: hasSignatureRoute.value ? 668 : 1096,
            statsCols: 4,
            prsY: hasSignatureRoute.value ? 426 : 472,
            prsW: hasSignatureRoute.value ? 668 : 1096,
        };
    }

    return {
        titleY: 176,
        heatmapBox: { x: 64, y: 204, w: 952, h: 214 },
        routeBox: { x: 64, y: 458, w: 952, h: 326 },
        statsX: 64,
        statsY: hasSignatureRoute.value ? 842 : 494,
        statsW: 952,
        statsCols: 4,
        prsY: hasSignatureRoute.value ? 970 : 668,
        prsW: 952,
    };
});

const heatmapData = computed(() => {
    const year = props.recap.selected_year;
    const prefix = `${year}-`;
    const entries = props.recap.annual_summary.daily.filter((e) =>
        e.date.startsWith(prefix),
    );

    const hasDuration = entries.some((e) => e.duration_seconds > 0);
    const hasDistance =
        !hasDuration && entries.some((e) => e.distance_meters > 0);
    const dailyMap = new Map<string, number>();

    for (const entry of entries) {
        const value = hasDuration
            ? entry.duration_seconds
            : hasDistance
              ? entry.distance_meters
              : entry.activities;

        if (value > 0) {
            dailyMap.set(entry.date, (dailyMap.get(entry.date) ?? 0) + value);
        }
    }

    const activeScores = Array.from(dailyMap.values()).sort((a, b) => a - b);
    const q1 = activeScores[Math.floor(activeScores.length * 0.25)] ?? 1;
    const q2 = activeScores[Math.floor(activeScores.length * 0.5)] ?? 2;
    const q3 = activeScores[Math.floor(activeScores.length * 0.75)] ?? 3;

    const totalDays = isLeapYear(year) ? 366 : 365;
    const jan1 = new Date(Date.UTC(year, 0, 1));
    const startOffset = (jan1.getUTCDay() + 6) % 7;
    const totalCols = Math.ceil((startOffset + totalDays) / 7);

    const box = layout.value.heatmapBox;
    const labelTop = 26;
    const availW = box.w;
    const availH = box.h - labelTop;
    const gap =
        props.aspect === 'landscape' && hasSignatureRoute.value ? 2.5 : 3.5;
    const cellSize = Math.min(
        (availW - gap * (totalCols - 1)) / totalCols,
        (availH - gap * 6) / 7,
    );
    const gridW = totalCols * cellSize + (totalCols - 1) * gap;
    const gridH = 7 * cellSize + 6 * gap;
    const originX = box.x + (availW - gridW) / 2;
    const originY = box.y + labelTop + (availH - gridH) / 2;

    const cells: Array<{
        x: number;
        y: number;
        size: number;
        rx: number;
        tier: number;
    }> = [];
    const monthMarkers: Array<{ label: string; x: number }> = [];
    let lastMonth = -1;

    for (let dayOffset = 0; dayOffset < totalDays; dayOffset++) {
        const d = new Date(Date.UTC(year, 0, 1 + dayOffset));
        const m = d.getUTCMonth();
        const dayNum = d.getUTCDate();
        const iso = `${year}-${String(m + 1).padStart(2, '0')}-${String(dayNum).padStart(2, '0')}`;
        const slot = startOffset + dayOffset;
        const col = Math.floor(slot / 7);
        const row = slot % 7;
        const val = dailyMap.get(iso) ?? 0;

        let tier = 0;

        if (val > 0) {
            if (val >= q3) {
                tier = 4;
            } else if (val >= q2) {
                tier = 3;
            } else if (val >= q1) {
                tier = 2;
            } else {
                tier = 1;
            }
        }

        if (m !== lastMonth) {
            lastMonth = m;
            monthMarkers.push({
                label: MONTH_SHORT_NAMES[m].toUpperCase(),
                x: originX + col * (cellSize + gap),
            });
        }

        cells.push({
            x: Number((originX + col * (cellSize + gap)).toFixed(1)),
            y: Number((originY + row * (cellSize + gap)).toFixed(1)),
            size: Number(cellSize.toFixed(1)),
            rx: Number(Math.max(1.5, cellSize * 0.24).toFixed(1)),
            tier,
        });
    }

    return {
        cells,
        monthMarkers,
        labelY: box.y + 14,
    };
});

const projectedSignatureRoute = computed(() => {
    if (!hasSignatureRoute.value) {
        return null;
    }

    const box = layout.value.routeBox;
    const padTop = 58;
    const padBottom = 56;

    return projectCoordinatesToSvg(activeRoutePoints.value, {
        width: box.w,
        height: box.h - padTop - padBottom,
        padding: 28,
        offsetX: box.x,
        offsetY: box.y + padTop,
    });
});

const summaryStats = computed(() => {
    const l = layout.value;
    const colW = l.statsW / l.statsCols;
    const rowH = props.aspect === 'story' ? 116 : 84;

    const raw = [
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
        {
            label: 'ELEVATION',
            value: formatElevation(props.recap.totals.elevation_gain),
        },
        {
            label: 'ACTIVE DAYS',
            value: formatNumber(props.recap.totals.active_days, 0),
        },
    ];

    return raw.map((item, idx) => ({
        ...item,
        x: l.statsX + (idx % l.statsCols) * colW,
        y: l.statsY + Math.floor(idx / l.statsCols) * rowH,
    }));
});

const effortStrip = computed(() => {
    const allEfforts = props.recap.milestones.best_efforts;
    const prs = allEfforts.filter((e) => e.is_all_time_pr);
    const hasPrs = prs.length > 0;
    const selected = (hasPrs ? prs : allEfforts).slice(0, 3);

    if (selected.length === 0) {
        return null;
    }

    const l = layout.value;
    const gap = 14;
    const cardW = (l.prsW - gap * (selected.length - 1)) / selected.length;
    const cardH = props.aspect === 'landscape' ? 92 : 112;

    return {
        heading: hasPrs ? 'TOP PERSONAL RECORDS' : 'BEST EFFORTS',
        y: l.prsY,
        items: selected.map((effort, idx) => ({
            id: effort.id,
            label: truncateText(
                `${effort.distance_label} · ${effort.sport_label}`,
                props.aspect === 'landscape' ? 18 : 22,
            ),
            time: formatDurationClock(effort.elapsed_seconds),
            shaved:
                effort.improvement_seconds && effort.improvement_seconds > 0
                    ? formatSignedDuration(-effort.improvement_seconds, {
                          compactUnderMinute: true,
                      })
                    : null,
            accent: effort.accent_hex || props.primaryAccent,
            x: l.statsX + idx * (cardW + gap),
            y: l.prsY + 18,
            w: cardW,
            h: cardH,
        })),
    };
});
</script>

<template>
    <g>
        <text
            :x="frame.padX"
            :y="layout.titleY"
            :fill="palette.textPrimary"
            :font-family="FONT_SANS"
            :font-size="aspect === 'landscape' ? 36 : 48"
            font-weight="800"
            letter-spacing="-1.5"
        >
            {{ recap.selected_year }} Calendar
        </text>

        <g>
            <text
                v-for="marker in heatmapData.monthMarkers"
                :key="marker.label"
                :x="marker.x"
                :y="heatmapData.labelY"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                :font-size="aspect === 'landscape' ? 9 : 11"
                font-weight="600"
                letter-spacing="0.8"
            >
                {{ marker.label }}
            </text>
            <rect
                v-for="(cell, idx) in heatmapData.cells"
                :key="idx"
                :x="cell.x"
                :y="cell.y"
                :width="cell.size"
                :height="cell.size"
                :rx="cell.rx"
                :fill="
                    cell.tier === 0
                        ? palette.heatEmpty
                        : palette.heatLevels[cell.tier - 1]
                "
            />
        </g>

        <g
            v-if="
                hasSignatureRoute &&
                projectedSignatureRoute &&
                recap.milestones.most_repeated_route
            "
        >
            <rect
                :x="layout.routeBox.x"
                :y="layout.routeBox.y"
                :width="layout.routeBox.w"
                :height="layout.routeBox.h"
                rx="20"
                :fill="palette.panelFill"
                :stroke="palette.panelStroke"
                stroke-width="1"
            />
            <text
                :x="layout.routeBox.x + 22"
                :y="layout.routeBox.y + 32"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="700"
                letter-spacing="1.6"
            >
                TOP ROUTE ·
                {{ recap.milestones.most_repeated_route.visits_in_year }}×
            </text>
            <path
                :d="projectedSignatureRoute.pathD"
                fill="none"
                :stroke="palette.routeHalo"
                :stroke-opacity="palette.routeHaloOpacity"
                stroke-width="10"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <path
                :d="projectedSignatureRoute.pathD"
                fill="none"
                :stroke="palette.routeStroke"
                stroke-width="3.5"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <template v-if="!privacyMode">
                <circle
                    :cx="projectedSignatureRoute.start.x"
                    :cy="projectedSignatureRoute.start.y"
                    r="5"
                    :fill="palette.routeStroke"
                    :stroke="palette.dotInner"
                    stroke-width="2"
                />
                <circle
                    :cx="projectedSignatureRoute.end.x"
                    :cy="projectedSignatureRoute.end.y"
                    r="5"
                    :fill="palette.textPrimary"
                    :stroke="palette.dotInner"
                    stroke-width="2"
                />
            </template>
            <text
                :x="layout.routeBox.x + 22"
                :y="layout.routeBox.y + layout.routeBox.h - 22"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 18 : 22"
                font-weight="700"
            >
                {{
                    truncateText(
                        recap.milestones.most_repeated_route.name,
                        aspect === 'landscape' ? 24 : 40,
                    )
                }}
            </text>
            <text
                :x="layout.routeBox.x + layout.routeBox.w - 22"
                :y="layout.routeBox.y + layout.routeBox.h - 22"
                text-anchor="end"
                :fill="palette.textSecondary"
                :font-family="FONT_MONO"
                font-size="13"
                font-weight="600"
            >
                {{
                    formatDistanceCompact(
                        recap.milestones.most_repeated_route.distance_meters,
                        1,
                    )
                }}
            </text>
        </g>

        <g v-for="stat in summaryStats" :key="stat.label">
            <text
                :x="stat.x"
                :y="stat.y"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.5"
            >
                {{ stat.label }}
            </text>
            <text
                :x="stat.x"
                :y="stat.y + (aspect === 'landscape' ? 34 : 44)"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 26 : 36"
                font-weight="800"
                letter-spacing="-1"
            >
                {{ stat.value }}
            </text>
        </g>

        <g v-if="effortStrip">
            <text
                :x="layout.statsX"
                :y="effortStrip.y"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.6"
            >
                {{ effortStrip.heading }}
            </text>
            <g v-for="pr in effortStrip.items" :key="pr.id">
                <rect
                    :x="pr.x"
                    :y="pr.y"
                    :width="pr.w"
                    :height="pr.h"
                    rx="14"
                    :fill="palette.panelFill"
                    :stroke="palette.panelStroke"
                    stroke-width="1"
                />
                <text
                    :x="pr.x + 16"
                    :y="pr.y + 30"
                    :fill="palette.textSecondary"
                    :font-family="FONT_MONO"
                    font-size="11"
                    font-weight="600"
                >
                    {{ pr.label }}
                </text>
                <text
                    :x="pr.x + 16"
                    :y="pr.y + (aspect === 'landscape' ? 66 : 74)"
                    :fill="palette.textPrimary"
                    :font-family="FONT_SANS"
                    :font-size="aspect === 'landscape' ? 24 : 30"
                    font-weight="800"
                >
                    {{ pr.time }}
                </text>
                <text
                    v-if="pr.shaved"
                    :x="pr.x + pr.w - 16"
                    :y="pr.y + (aspect === 'landscape' ? 66 : 74)"
                    text-anchor="end"
                    :fill="palette.deltaPosText"
                    :font-family="FONT_MONO"
                    font-size="12"
                    font-weight="700"
                >
                    {{ pr.shaved }}
                </text>
            </g>
        </g>
    </g>
</template>
