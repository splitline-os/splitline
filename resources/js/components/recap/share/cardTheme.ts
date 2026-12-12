import type { RecapSportBreakdownItem } from '@/types/recap';

export type CardTemplate = 'overview' | 'rings' | 'persona' | 'heatmap';
export type CardAspectPreset = 'portrait' | 'story' | 'landscape';
export type CardThemePreset = 'dark' | 'light' | 'accent' | 'transparent';

export interface Box {
    x: number;
    y: number;
    w: number;
    h: number;
}

export interface CardFrameMetrics {
    width: number;
    height: number;
    padX: number;
    headerY: number;
    footerY: number;
}

export interface CardPalette {
    bgStart: string;
    bgEnd: string;
    glowColor: string;
    glowOpacity: number;
    frameStroke: string;
    hairline: string;
    panelFill: string;
    panelStroke: string;
    pillFill: string;
    pillStroke: string;
    textPrimary: string;
    textSecondary: string;
    textMuted: string;
    accent: string;
    accentSoft: string;
    chartStroke: string;
    chartFillTop: string;
    chartFillTopOpacity: number;
    ghostStroke: string;
    ringTrack: string;
    ringFill: string;
    ringPeakFill: string;
    deltaPosBg: string;
    deltaPosText: string;
    deltaNegBg: string;
    deltaNegText: string;
    brandBg: string;
    brandStroke: string;
    heatEmpty: string;
    heatLevels: [string, string, string, string];
    routeStroke: string;
    routeHalo: string;
    routeHaloOpacity: number;
    dotInner: string;
}

export const FONT_SANS =
    "'Instrument Sans', ui-sans-serif, system-ui, sans-serif";
export const FONT_MONO =
    "'IBM Plex Mono', ui-monospace, SFMono-Regular, Menlo, monospace";

export const CARD_FRAME_METRICS: Record<CardAspectPreset, CardFrameMetrics> = {
    portrait: {
        width: 1080,
        height: 1350,
        padX: 64,
        headerY: 58,
        footerY: 1272,
    },
    story: { width: 1080, height: 1920, padX: 64, headerY: 112, footerY: 1816 },
    landscape: {
        width: 1200,
        height: 630,
        padX: 52,
        headerY: 38,
        footerY: 578,
    },
};

function parseChannel(slice: string, fallback: number): number {
    const parsed = Number.parseInt(slice, 16);

    return Number.isNaN(parsed) ? fallback : parsed;
}

export function parseHex(hex: string): [number, number, number] {
    const clean = hex.replace('#', '');

    return [
        parseChannel(clean.slice(0, 2), 5),
        parseChannel(clean.slice(2, 4), 150),
        parseChannel(clean.slice(4, 6), 105),
    ];
}

export function mixHex(hexA: string, hexB: string, weightB: number): string {
    const [r1, g1, b1] = parseHex(hexA);
    const [r2, g2, b2] = parseHex(hexB);
    const w = Math.min(1, Math.max(0, weightB));
    const r = Math.round(r1 * (1 - w) + r2 * w);
    const g = Math.round(g1 * (1 - w) + g2 * w);
    const b = Math.round(b1 * (1 - w) + b2 * w);

    return `#${[r, g, b].map((c) => c.toString(16).padStart(2, '0')).join('')}`;
}

export function hexToRgba(hex: string, alpha: number): string {
    const [r, g, b] = parseHex(hex);

    return `rgba(${r},${g},${b},${alpha})`;
}

export function buildCardPalette(
    themePreset: CardThemePreset,
    accent: string,
): CardPalette {
    if (themePreset === 'light') {
        return {
            bgStart: '#f7f7f5',
            bgEnd: '#ffffff',
            glowColor: accent,
            glowOpacity: 0.1,
            frameStroke: '#e4e4e7',
            hairline: '#e4e4e7',
            panelFill: '#ffffff',
            panelStroke: '#e4e4e7',
            pillFill: '#f1f1ef',
            pillStroke: '#e4e4e7',
            textPrimary: '#09090b',
            textSecondary: '#3f3f46',
            textMuted: '#71717a',
            accent,
            accentSoft: hexToRgba(accent, 0.14),
            chartStroke: accent,
            chartFillTop: accent,
            chartFillTopOpacity: 0.24,
            ghostStroke: '#a1a1aa',
            ringTrack: '#e4e4e7',
            ringFill: accent,
            ringPeakFill: mixHex(accent, '#09090b', 0.18),
            deltaPosBg: 'rgba(16,185,129,0.12)',
            deltaPosText: '#047857',
            deltaNegBg: 'rgba(244,63,94,0.12)',
            deltaNegText: '#be123c',
            brandBg: '#18181b',
            brandStroke: '#10b981',
            heatEmpty: '#ebebea',
            heatLevels: [
                hexToRgba(accent, 0.28),
                hexToRgba(accent, 0.52),
                hexToRgba(accent, 0.78),
                accent,
            ],
            routeStroke: accent,
            routeHalo: accent,
            routeHaloOpacity: 0.2,
            dotInner: '#ffffff',
        };
    }

    if (themePreset === 'accent') {
        const bgStart = mixHex(accent, '#09090b', 0.24);
        const bgEnd = mixHex(accent, '#05080b', 0.68);
        const brightTint = mixHex(accent, '#ffffff', 0.68);

        return {
            bgStart,
            bgEnd,
            glowColor: mixHex(accent, '#ffffff', 0.35),
            glowOpacity: 0.28,
            frameStroke: 'rgba(255,255,255,0.18)',
            hairline: 'rgba(255,255,255,0.18)',
            panelFill: 'rgba(255,255,255,0.09)',
            panelStroke: 'rgba(255,255,255,0.18)',
            pillFill: 'rgba(255,255,255,0.14)',
            pillStroke: 'rgba(255,255,255,0.22)',
            textPrimary: '#ffffff',
            textSecondary: 'rgba(255,255,255,0.88)',
            textMuted: 'rgba(255,255,255,0.72)',
            accent: '#ffffff',
            accentSoft: 'rgba(255,255,255,0.18)',
            chartStroke: '#ffffff',
            chartFillTop: '#ffffff',
            chartFillTopOpacity: 0.28,
            ghostStroke: 'rgba(255,255,255,0.45)',
            ringTrack: 'rgba(255,255,255,0.18)',
            ringFill: '#ffffff',
            ringPeakFill: brightTint,
            deltaPosBg: 'rgba(255,255,255,0.18)',
            deltaPosText: '#ffffff',
            deltaNegBg: 'rgba(0,0,0,0.24)',
            deltaNegText: 'rgba(255,255,255,0.9)',
            brandBg: '#ffffff',
            brandStroke: bgStart,
            heatEmpty: 'rgba(255,255,255,0.12)',
            heatLevels: [
                'rgba(255,255,255,0.34)',
                'rgba(255,255,255,0.56)',
                'rgba(255,255,255,0.78)',
                '#ffffff',
            ],
            routeStroke: '#ffffff',
            routeHalo: '#ffffff',
            routeHaloOpacity: 0.26,
            dotInner: bgEnd,
        };
    }

    if (themePreset === 'transparent') {
        return {
            bgStart: '#0d0e12',
            bgEnd: '#0d0e12',
            glowColor: '#ffffff',
            glowOpacity: 0,
            frameStroke: 'none',
            hairline: 'rgba(255,255,255,0.26)',
            panelFill: 'rgba(255,255,255,0.06)',
            panelStroke: 'rgba(255,255,255,0.28)',
            pillFill: 'rgba(255,255,255,0.12)',
            pillStroke: 'rgba(255,255,255,0.3)',
            textPrimary: '#ffffff',
            textSecondary: 'rgba(255,255,255,0.9)',
            textMuted: 'rgba(255,255,255,0.76)',
            accent: '#ffffff',
            accentSoft: 'rgba(255,255,255,0.16)',
            chartStroke: '#ffffff',
            chartFillTop: '#ffffff',
            chartFillTopOpacity: 0.22,
            ghostStroke: 'rgba(255,255,255,0.5)',
            ringTrack: 'rgba(255,255,255,0.2)',
            ringFill: '#ffffff',
            ringPeakFill: '#ffffff',
            deltaPosBg: 'rgba(255,255,255,0.16)',
            deltaPosText: '#ffffff',
            deltaNegBg: 'rgba(255,255,255,0.12)',
            deltaNegText: 'rgba(255,255,255,0.88)',
            brandBg: '#ffffff',
            brandStroke: '#09090b',
            heatEmpty: 'rgba(255,255,255,0.14)',
            heatLevels: [
                'rgba(255,255,255,0.36)',
                'rgba(255,255,255,0.58)',
                'rgba(255,255,255,0.8)',
                '#ffffff',
            ],
            routeStroke: '#ffffff',
            routeHalo: '#000000',
            routeHaloOpacity: 0.45,
            dotInner: '#09090b',
        };
    }

    return {
        bgStart: '#0d0e12',
        bgEnd: '#13151b',
        glowColor: accent,
        glowOpacity: 0.2,
        frameStroke: 'rgba(255,255,255,0.08)',
        hairline: 'rgba(255,255,255,0.1)',
        panelFill: 'rgba(255,255,255,0.035)',
        panelStroke: 'rgba(255,255,255,0.09)',
        pillFill: 'rgba(255,255,255,0.07)',
        pillStroke: 'rgba(255,255,255,0.12)',
        textPrimary: '#fafafa',
        textSecondary: '#d4d4d8',
        textMuted: '#a1a1aa',
        accent,
        accentSoft: hexToRgba(accent, 0.18),
        chartStroke: accent,
        chartFillTop: accent,
        chartFillTopOpacity: 0.28,
        ghostStroke: 'rgba(255,255,255,0.32)',
        ringTrack: 'rgba(255,255,255,0.1)',
        ringFill: accent,
        ringPeakFill: mixHex(accent, '#ffffff', 0.22),
        deltaPosBg: 'rgba(16,185,129,0.16)',
        deltaPosText: '#34d399',
        deltaNegBg: 'rgba(244,63,94,0.16)',
        deltaNegText: '#fb7185',
        brandBg: '#f4f4f5',
        brandStroke: '#10b981',
        heatEmpty: 'rgba(255,255,255,0.07)',
        heatLevels: [
            hexToRgba(accent, 0.3),
            hexToRgba(accent, 0.54),
            hexToRgba(accent, 0.78),
            accent,
        ],
        routeStroke: accent,
        routeHalo: accent,
        routeHaloOpacity: 0.3,
        dotInner: '#0d0e12',
    };
}

export function truncateText(
    value: string | number | null | undefined,
    maxChars: number,
): string {
    const clean = String(value ?? '').trim();

    if (clean.length <= maxChars) {
        return clean;
    }

    return `${clean.slice(0, Math.max(1, maxChars - 1))}…`;
}

export function formatCardDistance(
    meters: number,
    formatDistance: (m: number, decimals?: number) => string,
    formatDistanceCompact: (m: number, decimals?: number) => string,
): string {
    return meters >= 100000
        ? formatDistance(meters, 0)
        : formatDistanceCompact(meters, 1);
}

export interface SportMixSegment {
    key: string;
    label: string;
    share: number;
    x: number;
    w: number;
    color: string;
}

export function buildSportMixSegments(
    breakdown: RecapSportBreakdownItem[],
    startX: number,
    totalW: number,
    themePreset: CardThemePreset,
    primaryAccent: string,
): SportMixSegment[] {
    if (breakdown.length === 0) {
        return [];
    }

    const gap = breakdown.length > 1 ? 4 : 0;
    const usableW = Math.max(1, totalW - gap * (breakdown.length - 1));
    const minSegW = Math.min(6, usableW / breakdown.length);
    const totalShare =
        breakdown.reduce((sum, s) => sum + Math.max(0, s.share_pct), 0) || 100;
    const rawWidths = breakdown.map((s) =>
        Math.max(minSegW, (Math.max(0, s.share_pct) / totalShare) * usableW),
    );
    const rawTotal = rawWidths.reduce((sum, w) => sum + w, 0);
    const scale = rawTotal > usableW ? usableW / rawTotal : 1;

    let cursor = startX;
    const maxEnd = startX + totalW;

    return breakdown.map((sport, idx) => {
        const scaledW = rawWidths[idx] * scale;
        const w =
            idx === breakdown.length - 1
                ? Math.max(0, maxEnd - cursor)
                : Math.min(scaledW, Math.max(0, maxEnd - cursor));
        const seg: SportMixSegment = {
            key: sport.key,
            label: sport.label,
            share: Math.round(sport.share_pct),
            x: Number(cursor.toFixed(1)),
            w: Number(w.toFixed(1)),
            color:
                themePreset === 'transparent'
                    ? `rgba(255,255,255,${Math.max(0.28, 0.95 - idx * 0.2)})`
                    : themePreset === 'accent'
                      ? idx === 0
                          ? '#ffffff'
                          : `rgba(255,255,255,${Math.max(0.26, 0.72 - idx * 0.16)})`
                      : sport.accent_hex || primaryAccent,
        };
        cursor += w + gap;

        return seg;
    });
}
