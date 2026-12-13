<script setup lang="ts">
import { computed } from 'vue';
import RecapPersonaEmblem from '@/components/recap/RecapPersonaEmblem.vue';
import {
    type Box,
    type CardAspectPreset,
    type CardFrameMetrics,
    type CardPalette,
    FONT_MONO,
    FONT_SANS,
    truncateText,
} from '@/components/recap/share/cardTheme';
import { formatDurationHuman, formatNumber } from '@/lib/format';
import { formatDeltaPct, resolveSportYoyDelta } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import type { AnnualRecapPageProps, RecapPersonaKey } from '@/types/recap';

const props = defineProps<{
    recap: AnnualRecapPageProps;
    aspect: CardAspectPreset;
    palette: CardPalette;
    frame: CardFrameMetrics;
    showYoy: boolean;
    privacyMode: boolean;
}>();

const { formatDistanceCompact } = useUnits();

interface PersonaLayout {
    emblemX: number;
    emblemY: number;
    emblemSize: number;
    titleX: number;
    titleY: number;
    titleSize: number;
    titleAnchor: 'start' | 'middle';
    badgeX: number;
    badgeY: number;
    heroBox: Box;
    runnerArea: Box;
    runnerCols: number;
    placesY: number | null;
}

const LAYOUTS: Record<CardAspectPreset, PersonaLayout> = {
    portrait: {
        emblemX: 64,
        emblemY: 162,
        emblemSize: 120,
        titleX: 214,
        titleY: 224,
        titleSize: 56,
        titleAnchor: 'start',
        badgeX: 214,
        badgeY: 244,
        heroBox: { x: 64, y: 332, w: 952, h: 256 },
        runnerArea: { x: 64, y: 616, w: 952, h: 204 },
        runnerCols: 3,
        placesY: 882,
    },
    story: {
        emblemX: 460,
        emblemY: 220,
        emblemSize: 160,
        titleX: 540,
        titleY: 444,
        titleSize: 66,
        titleAnchor: 'middle',
        badgeX: 380,
        badgeY: 468,
        heroBox: { x: 64, y: 556, w: 952, h: 316 },
        runnerArea: { x: 64, y: 904, w: 952, h: 244 },
        runnerCols: 3,
        placesY: 1218,
    },
    landscape: {
        emblemX: 52,
        emblemY: 120,
        emblemSize: 108,
        titleX: 52,
        titleY: 288,
        titleSize: 44,
        titleAnchor: 'start',
        badgeX: 52,
        badgeY: 312,
        heroBox: { x: 472, y: 108, w: 676, h: 214 },
        runnerArea: { x: 472, y: 344, w: 676, h: 176 },
        runnerCols: 3,
        placesY: null,
    },
};

const layout = computed<PersonaLayout>(() => LAYOUTS[props.aspect]);

const personaKey = computed<RecapPersonaKey>(
    () => props.recap.persona?.key ?? 'dedicated',
);

const personaTitle = computed<string>(
    () => props.recap.persona?.title ?? `${props.recap.selected_year} Recap`,
);

const personaStatBadge = computed<string | null>(() => {
    const p = props.recap.persona;

    if (!p?.stat_value) {
        return null;
    }

    return `${p.stat_label.toUpperCase()} · ${p.stat_value}`;
});

const heroSport = computed(() => {
    const sport = props.recap.sport_breakdown[0];

    if (!sport) {
        return null;
    }

    const delta = props.showYoy ? resolveSportYoyDelta(sport) : null;

    return {
        ...sport,
        primaryValue:
            sport.distance_meters > 0
                ? formatDistanceCompact(sport.distance_meters, 1)
                : formatDurationHuman(sport.duration_seconds),
        secondaryValue:
            sport.distance_meters > 0
                ? formatDurationHuman(sport.duration_seconds)
                : null,
        deltaText: delta !== null ? formatDeltaPct(delta.pct) : null,
        deltaPositive: (delta?.pct ?? 0) >= 0,
    };
});

const runnerUpCards = computed(() => {
    const area = layout.value.runnerArea;
    const list = props.recap.sport_breakdown.slice(1, 4);

    if (list.length === 0) {
        return [];
    }

    const gap = 16;
    const cardW = (area.w - gap * (list.length - 1)) / list.length;

    return list.map((sport, idx) => {
        const delta = props.showYoy ? resolveSportYoyDelta(sport) : null;

        return {
            key: sport.key,
            rank: idx + 2,
            label: truncateText(sport.label, 14),
            share: `${sport.share_pct.toFixed(0)}%`,
            value:
                sport.distance_meters > 0
                    ? formatDistanceCompact(sport.distance_meters, 1)
                    : formatDurationHuman(sport.duration_seconds),
            countLabel: `${formatNumber(sport.count, 0)} ${sport.count === 1 ? 'session' : 'sessions'}`,
            accent: sport.accent_hex || props.palette.accent,
            deltaText: delta !== null ? formatDeltaPct(delta.pct) : null,
            deltaPositive: (delta?.pct ?? 0) >= 0,
            x: area.x + idx * (cardW + gap),
            y: area.y,
            w: cardW,
            h: area.h,
        };
    });
});

const placeCards = computed(() => {
    if (props.privacyMode || layout.value.placesY === null) {
        return [];
    }

    const list = props.recap.places.top_places.slice(0, 3);

    if (list.length === 0) {
        return [];
    }

    const padX = props.frame.padX;
    const totalW = props.frame.width - padX * 2;
    const gap = 16;
    const cardW = (totalW - gap * (list.length - 1)) / list.length;

    return list.map((place, idx) => ({
        name: truncateText(place.name, 18),
        meta: `${formatNumber(place.count, 0)} ${place.count === 1 ? 'session' : 'sessions'}`,
        x: padX + idx * (cardW + gap),
        y: layout.value.placesY! + 20,
        w: cardW,
        h: props.aspect === 'story' ? 116 : 96,
    }));
});
</script>

<template>
    <g>
        <rect
            :x="layout.emblemX"
            :y="layout.emblemY"
            :width="layout.emblemSize"
            :height="layout.emblemSize"
            rx="28"
            :fill="palette.panelFill"
            :stroke="palette.panelStroke"
            stroke-width="1.25"
        />
        <RecapPersonaEmblem
            :persona-key="personaKey"
            :accent-hex="palette.accent"
            :stroke-color="palette.textPrimary"
            :size="layout.emblemSize - 24"
            :x="layout.emblemX + 12"
            :y="layout.emblemY + 12"
        />

        <text
            :x="layout.titleX"
            :y="layout.titleY - (aspect === 'story' ? 54 : 46)"
            :text-anchor="layout.titleAnchor"
            :fill="palette.accent"
            :font-family="FONT_MONO"
            font-size="12"
            font-weight="700"
            letter-spacing="2"
        >
            PERSONA
        </text>
        <text
            :x="layout.titleX"
            :y="layout.titleY"
            :text-anchor="layout.titleAnchor"
            :fill="palette.textPrimary"
            :font-family="FONT_SANS"
            :font-size="layout.titleSize"
            font-weight="800"
            letter-spacing="-1.5"
        >
            {{ personaTitle }}
        </text>

        <g v-if="personaStatBadge">
            <rect
                :x="layout.badgeX"
                :y="layout.badgeY"
                width="320"
                height="34"
                rx="17"
                :fill="palette.pillFill"
                :stroke="palette.pillStroke"
                stroke-width="1"
            />
            <text
                :x="layout.badgeX + 160"
                :y="layout.badgeY + 21"
                text-anchor="middle"
                :fill="palette.textPrimary"
                :font-family="FONT_MONO"
                font-size="12"
                font-weight="700"
                letter-spacing="1"
            >
                {{ personaStatBadge }}
            </text>
        </g>

        <g v-if="heroSport">
            <rect
                :x="layout.heroBox.x"
                :y="layout.heroBox.y"
                :width="layout.heroBox.w"
                :height="layout.heroBox.h"
                rx="22"
                :fill="palette.panelFill"
                :stroke="palette.panelStroke"
                stroke-width="1.25"
            />
            <text
                :x="layout.heroBox.x + 28"
                :y="layout.heroBox.y + 42"
                :fill="palette.accent"
                :font-family="FONT_MONO"
                font-size="12"
                font-weight="700"
                letter-spacing="1.6"
            >
                #1 SPORT · {{ heroSport.share_pct.toFixed(0) }}%
            </text>
            <text
                :x="layout.heroBox.x + 28"
                :y="layout.heroBox.y + 92"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 38 : 46"
                font-weight="800"
                letter-spacing="-1"
            >
                {{ heroSport.label }}
            </text>
            <text
                :x="layout.heroBox.x + 28"
                :y="layout.heroBox.y + (aspect === 'landscape' ? 156 : 176)"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 44 : 58"
                font-weight="800"
                letter-spacing="-1.5"
            >
                {{ heroSport.primaryValue }}
            </text>
            <text
                :x="layout.heroBox.x + 28"
                :y="layout.heroBox.y + layout.heroBox.h - 24"
                :fill="palette.textSecondary"
                :font-family="FONT_MONO"
                font-size="13"
                font-weight="500"
            >
                {{ formatNumber(heroSport.count, 0) }}
                {{ heroSport.count === 1 ? 'activity' : 'activities'
                }}{{
                    heroSport.secondaryValue
                        ? `  ·  ${heroSport.secondaryValue}`
                        : ''
                }}
            </text>

            <g v-if="heroSport.deltaText">
                <rect
                    :x="layout.heroBox.x + layout.heroBox.w - 122"
                    :y="layout.heroBox.y + 24"
                    width="94"
                    height="28"
                    rx="14"
                    :fill="
                        heroSport.deltaPositive
                            ? palette.deltaPosBg
                            : palette.deltaNegBg
                    "
                />
                <text
                    :x="layout.heroBox.x + layout.heroBox.w - 75"
                    :y="layout.heroBox.y + 42"
                    text-anchor="middle"
                    :fill="
                        heroSport.deltaPositive
                            ? palette.deltaPosText
                            : palette.deltaNegText
                    "
                    :font-family="FONT_MONO"
                    font-size="12"
                    font-weight="700"
                >
                    {{ heroSport.deltaText }}
                </text>
            </g>
        </g>

        <g v-for="card in runnerUpCards" :key="card.key">
            <rect
                :x="card.x"
                :y="card.y"
                :width="card.w"
                :height="card.h"
                rx="18"
                :fill="palette.panelFill"
                :stroke="palette.panelStroke"
                stroke-width="1"
            />
            <text
                :x="card.x + 20"
                :y="card.y + 34"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="700"
                letter-spacing="1.2"
            >
                #{{ card.rank }} · {{ card.share }}
            </text>
            <text
                :x="card.x + 20"
                :y="card.y + 70"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 22 : 26"
                font-weight="800"
            >
                {{ card.label }}
            </text>
            <text
                :x="card.x + 20"
                :y="card.y + (aspect === 'landscape' ? 114 : 132)"
                :fill="palette.textPrimary"
                :font-family="FONT_SANS"
                :font-size="aspect === 'landscape' ? 26 : 32"
                font-weight="800"
            >
                {{ card.value }}
            </text>
            <text
                :x="card.x + 20"
                :y="card.y + card.h - 20"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="500"
            >
                {{ card.countLabel
                }}{{ card.deltaText ? ` · ${card.deltaText}` : '' }}
            </text>
        </g>

        <g v-if="placeCards.length > 0 && layout.placesY !== null">
            <text
                :x="frame.padX"
                :y="layout.placesY"
                :fill="palette.textMuted"
                :font-family="FONT_MONO"
                font-size="11"
                font-weight="600"
                letter-spacing="1.6"
            >
                PLACES ({{ recap.places.total_places }})
            </text>
            <g v-for="place in placeCards" :key="place.name">
                <rect
                    :x="place.x"
                    :y="place.y"
                    :width="place.w"
                    :height="place.h"
                    rx="16"
                    :fill="palette.panelFill"
                    :stroke="palette.panelStroke"
                    stroke-width="1"
                />
                <text
                    :x="place.x + 18"
                    :y="place.y + 38"
                    :fill="palette.textPrimary"
                    :font-family="FONT_SANS"
                    font-size="20"
                    font-weight="700"
                >
                    {{ place.name }}
                </text>
                <text
                    :x="place.x + 18"
                    :y="place.y + 68"
                    :fill="palette.textMuted"
                    :font-family="FONT_MONO"
                    font-size="12"
                    font-weight="500"
                >
                    {{ place.meta }}
                </text>
            </g>
        </g>
    </g>
</template>
