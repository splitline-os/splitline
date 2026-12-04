import type { StackedBarSegment } from '@/components/activities/StackedBar.vue';
import { formatNumber } from '@/lib/format';
import type {
    ActivityDerivedMetricsPayload,
    DecouplingMetric,
} from '@/types/activity';

export interface DerivedMetricMeta {
    code: string;
    efUnit: string;
    subtitle: string;
    basisDescription: string;
}

export interface DecouplingBadgeMeta {
    label: string;
    thresholdHint: string;
    badgeClass: string;
    dotClass: string;
    valueClass: string;
}

export interface PacingBadgeMeta {
    label: string;
    toneClass: string;
    icon: 'up' | 'even' | 'down';
}

export interface HrIntensitySplit {
    low: number;
    moderate: number;
    high: number;
}

export function hasDerivedDecoupling(
    metrics: ActivityDerivedMetricsPayload | null,
): boolean {
    return (
        metrics !== null &&
        metrics.decoupling_pct !== null &&
        Number.isFinite(metrics.decoupling_pct)
    );
}

export function hasDerivedEfficiencyFactor(
    metrics: ActivityDerivedMetricsPayload | null,
): boolean {
    return (
        metrics !== null &&
        metrics.efficiency_factor !== null &&
        Number.isFinite(metrics.efficiency_factor)
    );
}

export function hasDerivedPacing(
    metrics: ActivityDerivedMetricsPayload | null,
): boolean {
    return metrics !== null && metrics.pacing_strategy !== null;
}

export function hasDerivedHrSplit(
    metrics: ActivityDerivedMetricsPayload | null,
): boolean {
    return (
        metrics !== null &&
        metrics.hr_low_pct !== null &&
        metrics.hr_moderate_pct !== null &&
        metrics.hr_high_pct !== null
    );
}

export function hasAnyDerivedMetrics(
    metrics: ActivityDerivedMetricsPayload | null,
): boolean {
    return (
        hasDerivedDecoupling(metrics) ||
        hasDerivedEfficiencyFactor(metrics) ||
        hasDerivedPacing(metrics) ||
        hasDerivedHrSplit(metrics)
    );
}

export function getDerivedMetricMeta(
    metric: DecouplingMetric | null | undefined,
    efficiencyFactorUnit: (
        metric: DecouplingMetric | null | undefined,
    ) => string,
): DerivedMetricMeta {
    if (metric === 'power') {
        return {
            code: 'Pw:Hr',
            efUnit: 'W/bpm',
            subtitle: 'Power vs Heart Rate',
            basisDescription: 'Normalized Power ÷ Avg HR (W/bpm)',
        };
    }

    const paceEfUnit = efficiencyFactorUnit(metric);

    if (metric === 'gap') {
        return {
            code: 'Pa:Hr',
            efUnit: paceEfUnit,
            subtitle: 'Grade-Adjusted Pace vs HR',
            basisDescription: `Grade-Adjusted Pace ÷ Avg HR (${paceEfUnit})`,
        };
    }

    return {
        code: 'Spd:Hr',
        efUnit: paceEfUnit,
        subtitle: 'Speed vs Heart Rate',
        basisDescription: `Raw Speed ÷ Avg HR (${paceEfUnit})`,
    };
}

export function getDecouplingBadge(
    metrics: ActivityDerivedMetricsPayload | null,
): DecouplingBadgeMeta | null {
    const rating = metrics?.decoupling_rating;

    if (!hasDerivedDecoupling(metrics) || !rating) {
        return null;
    }

    const pct = metrics?.decoupling_pct ?? 0;

    // Strongly negative drift (HR falling vs output) usually means a skewed warm-up or HR data issue.
    if (pct < -5) {
        return {
            label: 'Negative Drift',
            thresholdHint: 'check warm-up / HR data',
            badgeClass:
                'border-sky-500/35 bg-sky-50 text-sky-700 dark:border-sky-500/30 dark:bg-sky-500/15 dark:text-sky-300',
            dotClass: 'bg-sky-500',
            valueClass: 'text-sky-700 dark:text-sky-400',
        };
    }

    if (rating === 'well_coupled') {
        return {
            label: 'Well Coupled',
            thresholdHint: '<5%',
            badgeClass:
                'border-emerald-500/35 bg-emerald-50 text-emerald-700 dark:border-emerald-500/30 dark:bg-emerald-500/15 dark:text-emerald-300',
            dotClass: 'bg-emerald-500',
            valueClass: 'text-emerald-700 dark:text-emerald-400',
        };
    }

    if (rating === 'moderate_drift') {
        return {
            label: 'Moderate Drift',
            thresholdHint: '5–10%',
            badgeClass:
                'border-amber-500/35 bg-amber-50 text-amber-700 dark:border-amber-500/30 dark:bg-amber-500/15 dark:text-amber-300',
            dotClass: 'bg-amber-500',
            valueClass: 'text-amber-700 dark:text-amber-400',
        };
    }

    return {
        label: 'High Drift',
        thresholdHint: '>10%',
        badgeClass:
            'border-rose-500/35 bg-rose-50 text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/15 dark:text-rose-300',
        dotClass: 'bg-rose-500',
        valueClass: 'text-rose-700 dark:text-rose-400',
    };
}

export function formatDecouplingPct(val: number | null | undefined): string {
    if (val === null || val === undefined || !Number.isFinite(val)) {
        return '—';
    }

    const prefix = val > 0 ? '+' : '';

    return `${prefix}${formatNumber(val, 1)}%`;
}

export function getPacingBadge(
    strategy: ActivityDerivedMetricsPayload['pacing_strategy'] | undefined,
): PacingBadgeMeta | null {
    if (!strategy) {
        return null;
    }

    if (strategy === 'negative_split') {
        return {
            label: 'Negative Split',
            toneClass: 'text-emerald-700 dark:text-emerald-400',
            icon: 'up',
        };
    }

    if (strategy === 'positive_split') {
        return {
            label: 'Positive Split',
            toneClass: 'text-amber-700 dark:text-amber-400',
            icon: 'down',
        };
    }

    return {
        label: 'Even Split',
        toneClass: 'text-sky-700 dark:text-sky-400',
        icon: 'even',
    };
}

export function formatSplitDirection(
    ratio: number | null | undefined,
): string | null {
    if (ratio === null || ratio === undefined || !Number.isFinite(ratio)) {
        return null;
    }

    const diffPct = (ratio - 1) * 100;

    if (Math.abs(diffPct) < 0.1) {
        return 'Even halves';
    }

    if (diffPct > 0) {
        return `+${formatNumber(diffPct, 1)}% faster 2nd half`;
    }

    return `−${formatNumber(Math.abs(diffPct), 1)}% slower 2nd half`;
}

export function getHrIntensitySegments(
    metrics: ActivityDerivedMetricsPayload | null,
): HrIntensitySplit {
    if (
        !metrics ||
        metrics.hr_low_pct === null ||
        metrics.hr_moderate_pct === null ||
        metrics.hr_high_pct === null
    ) {
        return { low: 0, moderate: 0, high: 0 };
    }

    return {
        low: Math.max(0, Math.min(100, metrics.hr_low_pct)),
        moderate: Math.max(0, Math.min(100, metrics.hr_moderate_pct)),
        high: Math.max(0, Math.min(100, metrics.hr_high_pct)),
    };
}

export function buildHrIntensityBarSegments(
    segments: HrIntensitySplit,
): StackedBarSegment[] {
    return [
        {
            key: 'low',
            label: 'Z1–2',
            pct: segments.low,
            barClass: 'bg-emerald-500',
            dotClass: 'bg-emerald-500',
            textClass: 'text-emerald-700 dark:text-emerald-400',
            title: `Easy Z1–Z2: ${formatNumber(segments.low, 1)}%`,
        },
        {
            key: 'moderate',
            label: 'Z3',
            pct: segments.moderate,
            barClass: 'bg-amber-500',
            dotClass: 'bg-amber-500',
            textClass: 'text-amber-700 dark:text-amber-400',
            title: `Moderate Z3: ${formatNumber(segments.moderate, 1)}%`,
        },
        {
            key: 'high',
            label: 'Z4–5',
            pct: segments.high,
            barClass: 'bg-rose-500',
            dotClass: 'bg-rose-500',
            textClass: 'text-rose-700 dark:text-rose-400',
            title: `Hard Z4–Z5: ${formatNumber(segments.high, 1)}%`,
        },
    ];
}
