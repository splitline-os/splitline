/**
 * Shared Tailwind class utilities for HR/Power zone bars, podium rank badges, and wind pills.
 */

const HR_ZONE_BAR_CLASSES: Record<number, string> = {
    1: 'bg-zinc-400 dark:bg-zinc-500',
    2: 'bg-sky-500',
    3: 'bg-emerald-500',
    4: 'bg-amber-500',
    5: 'bg-rose-500',
};

const POWER_ZONE_BAR_CLASSES: Record<number, string> = {
    1: 'bg-zinc-400 dark:bg-zinc-500',
    2: 'bg-sky-500',
    3: 'bg-emerald-500',
    4: 'bg-amber-500',
    5: 'bg-orange-500',
    6: 'bg-rose-500',
    7: 'bg-indigo-500',
};

export function hrZoneBarClass(zone: number): string {
    return HR_ZONE_BAR_CLASSES[zone] ?? 'bg-zinc-400';
}

export function powerZoneBarClass(zone: number): string {
    return POWER_ZONE_BAR_CLASSES[zone] ?? 'bg-sky-500';
}

export function rankBadgeClass(rank: number | null | undefined): string {
    if (rank === 1) {
        return 'border-amber-500/40 bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300';
    }

    if (rank === 2) {
        return 'border-zinc-300 bg-zinc-100 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
    }

    if (rank === 3) {
        return 'border-orange-500/35 bg-orange-50 text-orange-700 dark:bg-orange-500/15 dark:text-orange-300';
    }

    return 'border-zinc-200/80 bg-zinc-50 text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400';
}

export type WindBadgeLabel =
    | 'Headwind'
    | 'Tailwind'
    | 'Crosswind'
    | 'Calm'
    | 'headwind'
    | 'tailwind'
    | 'crosswind'
    | 'balanced'
    | 'calm'
    | (string & {});

export function windPillClass(label: WindBadgeLabel): string {
    switch (label.trim().toLowerCase()) {
        case 'headwind':
            return 'border-rose-500/25 bg-rose-500/10 text-rose-700 dark:text-rose-300';
        case 'tailwind':
            return 'border-emerald-500/25 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300';
        case 'crosswind':
            return 'border-amber-500/25 bg-amber-500/10 text-amber-700 dark:text-amber-300';
        default:
            return 'border-zinc-300/70 bg-zinc-100/80 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/70 dark:text-zinc-300';
    }
}
