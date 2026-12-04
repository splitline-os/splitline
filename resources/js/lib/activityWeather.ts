import {
    Cloud,
    CloudDrizzle,
    CloudFog,
    CloudLightning,
    CloudRain,
    CloudSun,
    Snowflake,
    Sun,
    Wind,
} from '@lucide/vue';
import type { Component } from 'vue';
import type { StackedBarSegment } from '@/components/activities/StackedBar.vue';
import { formatCompass } from '@/lib/wind';
import type { ActivityWeatherPayload } from '@/types/activity';

export const WEATHER_ICONS: Record<string, Component> = {
    wind: Wind,
    sun: Sun,
    'cloud-sun': CloudSun,
    cloud: Cloud,
    'cloud-rain': CloudRain,
    'cloud-drizzle': CloudDrizzle,
    'cloud-fog': CloudFog,
    snowflake: Snowflake,
    'cloud-lightning': CloudLightning,
};

export const WEATHER_ICON_CLASSES: Record<string, string> = {
    wind: 'bg-sky-500/10 text-sky-600 dark:bg-sky-400/10 dark:text-sky-400',
    sun: 'bg-amber-500/10 text-amber-600 dark:bg-amber-400/10 dark:text-amber-400',
    'cloud-sun':
        'bg-amber-500/10 text-amber-600 dark:bg-amber-400/10 dark:text-amber-400',
    cloud: 'bg-zinc-500/10 text-zinc-600 dark:bg-zinc-400/10 dark:text-zinc-300',
    'cloud-rain':
        'bg-blue-500/10 text-blue-600 dark:bg-blue-400/10 dark:text-blue-400',
    'cloud-drizzle':
        'bg-sky-500/10 text-sky-600 dark:bg-sky-400/10 dark:text-sky-400',
    'cloud-fog':
        'bg-zinc-500/10 text-zinc-500 dark:bg-zinc-400/10 dark:text-zinc-400',
    snowflake:
        'bg-cyan-500/10 text-cyan-600 dark:bg-cyan-400/10 dark:text-cyan-400',
    'cloud-lightning':
        'bg-violet-500/10 text-violet-600 dark:bg-violet-400/10 dark:text-violet-400',
};

const DEFAULT_ICON_BADGE_CLASS =
    'bg-zinc-500/10 text-zinc-600 dark:bg-zinc-400/10 dark:text-zinc-300';

export interface WindImpactSegments {
    head: number;
    cross: number;
    tail: number;
}

export interface NetEffectiveWindSummary {
    text: string;
    toneClass: string;
}

export function resolveWeatherIcon(icon: string | null | undefined): Component {
    return WEATHER_ICONS[icon ?? 'cloud'] ?? Cloud;
}

export function resolveWeatherIconBadgeClass(
    icon: string | null | undefined,
): string {
    return WEATHER_ICON_CLASSES[icon ?? 'cloud'] ?? DEFAULT_ICON_BADGE_CLASS;
}

export function formatWeatherSamplingMeta(
    weather: ActivityWeatherPayload | null,
    options: { includeRouteLabel?: boolean } = {},
): string {
    if (!weather) {
        return '';
    }

    if (weather.sampling_mode === 'route') {
        const count = weather.waypoint_count;
        const unit = count === 1 ? 'waypoint' : 'waypoints';

        return options.includeRouteLabel
            ? `${count} route ${unit}`
            : `${count} ${unit}`;
    }

    if (weather.sampling_mode === 'start_point') {
        return 'Start point';
    }

    return `${weather.waypoint_count} ${weather.sampling_mode.replace(/_/g, ' ')}`;
}

export function resolveWindCompass(
    weather: ActivityWeatherPayload | null,
): string {
    if (!weather) {
        return '—';
    }

    if (weather.wind_direction_compass) {
        return weather.wind_direction_compass;
    }

    if (weather.wind_direction_deg !== null) {
        return formatCompass(weather.wind_direction_deg);
    }

    return '—';
}

export function resolveWindBlowingToDeg(
    deg: number | null | undefined,
): number | null {
    if (deg === null || deg === undefined || !Number.isFinite(deg)) {
        return null;
    }

    return (((deg + 180) % 360) + 360) % 360;
}

export function hasWeatherWindImpact(
    weather: ActivityWeatherPayload | null,
): boolean {
    return (
        weather !== null &&
        weather.headwind_pct !== null &&
        Number.isFinite(weather.headwind_pct)
    );
}

export function computeWindImpactSegments(
    weather: ActivityWeatherPayload | null,
): WindImpactSegments {
    const head = Math.max(0, weather?.headwind_pct ?? 0);
    const cross = Math.max(0, weather?.crosswind_pct ?? 0);
    const tail = Math.max(0, weather?.tailwind_pct ?? 0);
    const sum = head + cross + tail;

    if (sum <= 0) {
        return { head: 0, cross: 0, tail: 0 };
    }

    const headRounded = Math.round((head / sum) * 100);
    const crossRounded = Math.round((cross / sum) * 100);
    const tailRounded = Math.max(0, 100 - headRounded - crossRounded);

    return {
        head: headRounded,
        cross: crossRounded,
        tail: tailRounded,
    };
}

export function buildWindImpactBarSegments(
    segments: WindImpactSegments,
): StackedBarSegment[] {
    return [
        {
            key: 'head',
            label: 'Headwind',
            pct: segments.head,
            barClass: 'bg-rose-500',
            dotClass: 'bg-rose-500',
            title: `Headwind ${segments.head}%`,
        },
        {
            key: 'cross',
            label: 'Crosswind',
            pct: segments.cross,
            barClass: 'bg-amber-500',
            dotClass: 'bg-amber-500',
            title: `Crosswind ${segments.cross}%`,
        },
        {
            key: 'tail',
            label: 'Tailwind',
            pct: segments.tail,
            barClass: 'bg-emerald-500',
            dotClass: 'bg-emerald-500',
            title: `Tailwind ${segments.tail}%`,
        },
    ];
}

export function formatNetEffectiveWind(
    kmh: number | null | undefined,
    formatSpeedKmh: (
        value: number | null | undefined,
        decimals?: number,
    ) => string,
): NetEffectiveWindSummary | null {
    if (kmh === null || kmh === undefined || !Number.isFinite(kmh)) {
        return null;
    }

    const normalized = Math.abs(kmh) < 0.05 ? 0 : kmh;
    const formatted = formatSpeedKmh(normalized, 1);
    const text = normalized > 0 ? `+${formatted}` : formatted;

    const toneClass =
        normalized <= -1
            ? 'text-rose-600 dark:text-rose-400'
            : normalized >= 1
              ? 'text-emerald-600 dark:text-emerald-400'
              : 'text-zinc-500 dark:text-zinc-400';

    return { text, toneClass };
}
