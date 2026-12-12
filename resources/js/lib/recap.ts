import { formatNumber, formatSignedNumber } from '@/lib/format';
import type {
    RecapMilestones,
    RecapMonthlyBucket,
    RecapPerspective,
    RecapSportBreakdownItem,
    RecapTotals,
} from '@/types/recap';

export function formatDeltaPct(pct: number | null | undefined): string {
    return formatSignedNumber(pct, 1, { suffix: '%' });
}

export function resolvePeakConsistencyMonth(
    monthly: RecapMonthlyBucket[],
): number | null {
    let bestMonth: number | null = null;
    let bestRatio = 0;
    let bestDays = 0;

    for (const bucket of monthly) {
        if (bucket.active_days <= 0 || bucket.days_in_month <= 0) {
            continue;
        }

        const ratio = bucket.active_days / bucket.days_in_month;

        if (
            ratio > bestRatio ||
            (ratio === bestRatio && bucket.active_days > bestDays)
        ) {
            bestRatio = ratio;
            bestDays = bucket.active_days;
            bestMonth = bucket.month;
        }
    }

    return bestMonth;
}

export interface SportYoyDelta {
    pct: number;
    metric: 'distance' | 'duration';
}

export function resolveSportYoyDelta(
    sport: RecapSportBreakdownItem,
): SportYoyDelta | null {
    if (sport.distance_meters > 0 && sport.yoy_distance_pct !== null) {
        return { pct: sport.yoy_distance_pct, metric: 'distance' };
    }

    if (sport.yoy_duration_pct !== null) {
        return { pct: sport.yoy_duration_pct, metric: 'duration' };
    }

    if (sport.yoy_distance_pct !== null) {
        return { pct: sport.yoy_distance_pct, metric: 'distance' };
    }

    return null;
}

export interface PerspectiveHighlight {
    key: string;
    label: string;
    accentClass: string;
}

export function buildPerspectiveHighlights(
    totals: RecapTotals,
    insights: RecapPerspective,
    milestones?: Pick<RecapMilestones, 'all_time_prs_count'>,
): PerspectiveHighlight[] {
    const items: PerspectiveHighlight[] = [];

    if (insights.days_in_motion >= 0.5) {
        items.push({
            key: 'motion',
            label: `${formatNumber(insights.days_in_motion, 1)} ${insights.days_in_motion === 1 ? 'day' : 'days'} moving`,
            accentClass: 'bg-sky-500',
        });
    }

    if (insights.everests_climbed >= 0.5) {
        items.push({
            key: 'everest',
            label: `${formatNumber(insights.everests_climbed, 1)}× Mt Everest`,
            accentClass: 'bg-amber-500',
        });
    }

    if (insights.marathons_covered >= 1) {
        const marathonLabel =
            insights.marathons_covered >= 10
                ? formatNumber(Math.round(insights.marathons_covered), 0)
                : formatNumber(insights.marathons_covered, 1);

        items.push({
            key: 'marathons',
            label: `${marathonLabel} ${Math.round(insights.marathons_covered) === 1 ? 'marathon' : 'marathons'}`,
            accentClass: 'bg-emerald-500',
        });
    }

    items.push({
        key: 'active-days',
        label: `${formatNumber(totals.active_days, 0)} active ${totals.active_days === 1 ? 'day' : 'days'} (${Math.round(insights.active_day_pct)}%)`,
        accentClass: 'bg-violet-500',
    });

    if (insights.total_heartbeats > 100_000) {
        items.push({
            key: 'heartbeats',
            label: `${formatNumber(insights.total_heartbeats / 1_000_000, 1)}M heartbeats`,
            accentClass: 'bg-rose-500',
        });
    }

    if (insights.cycling_kwh > 0) {
        items.push({
            key: 'cycling-kwh',
            label: `${formatNumber(insights.cycling_kwh, 1)} kWh cycling`,
            accentClass: 'bg-teal-500',
        });
    }

    if (milestones && milestones.all_time_prs_count > 0) {
        items.push({
            key: 'prs',
            label: `${formatNumber(milestones.all_time_prs_count, 0)} All-Time ${milestones.all_time_prs_count === 1 ? 'PR' : 'PRs'}`,
            accentClass: 'bg-amber-500',
        });
    }

    return items;
}
