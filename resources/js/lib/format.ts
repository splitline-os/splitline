const EMPTY_VALUE = '—';

const shortDateFormatter = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
});

export function isFiniteNumber(
    value: number | null | undefined,
): value is number {
    return value !== null && value !== undefined && Number.isFinite(value);
}

export function roundTo(value: number, decimals: number): number {
    const factor = 10 ** decimals;

    return Math.round(value * factor) / factor;
}

export function formatNumber(
    value: number | null | undefined,
    decimals?: number,
): string {
    if (!isFiniteNumber(value)) {
        return EMPTY_VALUE;
    }

    const options: Intl.NumberFormatOptions =
        decimals !== undefined
            ? {
                  minimumFractionDigits: decimals,
                  maximumFractionDigits: decimals,
              }
            : {};

    return new Intl.NumberFormat('en-US', options).format(value);
}

export function formatSignedNumber(
    value: number | null | undefined,
    decimals = 1,
    options?: {
        suffix?: string;
        zeroThreshold?: number;
        zeroLabel?: string;
    },
): string {
    if (!isFiniteNumber(value)) {
        return EMPTY_VALUE;
    }

    const threshold = options?.zeroThreshold ?? 0;
    const roundedAbs = roundTo(Math.abs(value), decimals);
    const isZero =
        roundedAbs === 0 || (threshold > 0 && Math.abs(value) < threshold);

    if (isZero) {
        return (
            options?.zeroLabel ??
            `${formatNumber(0, decimals)}${options?.suffix ?? ''}`
        );
    }

    const prefix = value > 0 ? '+' : '-';

    return `${prefix}${formatNumber(roundedAbs, decimals)}${options?.suffix ?? ''}`;
}

export function formatDurationClock(
    seconds: number | null | undefined,
): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds) ||
        seconds < 0
    ) {
        return EMPTY_VALUE;
    }

    const totalSeconds = Math.round(seconds);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const remainingSeconds = totalSeconds % 60;

    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, '0')}:${String(remainingSeconds).padStart(2, '0')}`;
    }

    return `${minutes}:${String(remainingSeconds).padStart(2, '0')}`;
}

export function formatDurationHuman(
    seconds: number | null | undefined,
): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds) ||
        seconds < 0
    ) {
        return EMPTY_VALUE;
    }

    const totalMinutes = Math.round(seconds / 60);

    if (totalMinutes === 0) {
        return seconds > 0 ? `${Math.round(seconds)}s` : '0m';
    }

    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;

    if (hours > 0 && minutes > 0) {
        return `${hours}h ${minutes}m`;
    }

    if (hours > 0) {
        return `${hours}h`;
    }

    return `${minutes}m`;
}

export function formatHoursCompact(seconds: number | null | undefined): string {
    if (!isFiniteNumber(seconds) || seconds <= 0) {
        return '0h';
    }

    const hours = seconds / 3600;

    if (hours >= 10) {
        return `${formatNumber(Math.round(hours), 0)}h`;
    }

    if (hours >= 1) {
        return `${formatNumber(hours, 1)}h`;
    }

    return `${Math.max(1, Math.round(seconds / 60))}m`;
}

export function formatDuration(seconds: number | null | undefined): string {
    return formatDurationClock(seconds);
}

export function formatSignedDuration(
    seconds: number | null | undefined,
    options?: {
        zeroLabel?: string;
        zeroThreshold?: number;
        compactUnderMinute?: boolean;
    },
): string {
    if (!isFiniteNumber(seconds)) {
        return EMPTY_VALUE;
    }

    const abs = Math.abs(seconds);
    const threshold = options?.zeroThreshold ?? 1;
    const roundedAbs = Math.round(abs);

    if (abs < threshold || roundedAbs === 0) {
        return options?.zeroLabel ?? '0:00';
    }

    const sign = seconds > 0 ? '+' : '-';

    if (options?.compactUnderMinute && roundedAbs < 60) {
        return `${sign}${roundedAbs}s`;
    }

    return `${sign}${formatDurationClock(roundedAbs)}`;
}

export function formatRecoveryTime(hours: number | null | undefined): string {
    if (
        hours === null ||
        hours === undefined ||
        !Number.isFinite(hours) ||
        hours <= 0
    ) {
        return EMPTY_VALUE;
    }

    if (hours >= 24) {
        const days = Math.floor(hours / 24);
        const remHours = Math.round(hours - days * 24);

        if (remHours >= 24) {
            return `${days + 1}d`;
        }

        return remHours > 0 ? `${days}d ${remHours}h` : `${days}d`;
    }

    return `${formatNumber(hours, hours % 1 === 0 ? 0 : 1)} h`;
}

export interface ComplianceTone {
    rating: 'Good' | 'Fair' | 'Low';
    badgeClass: string;
    textClass: string;
}

export function formatComplianceTone(pct: number): ComplianceTone {
    if (pct >= 85) {
        return {
            rating: 'Good',
            badgeClass:
                'border-emerald-500/35 bg-emerald-500/10 text-emerald-700 dark:border-emerald-400/30 dark:bg-emerald-500/15 dark:text-emerald-300',
            textClass: 'text-emerald-700 dark:text-emerald-400',
        };
    }

    if (pct >= 65) {
        return {
            rating: 'Fair',
            badgeClass:
                'border-amber-500/35 bg-amber-500/10 text-amber-700 dark:border-amber-400/30 dark:bg-amber-500/15 dark:text-amber-300',
            textClass: 'text-amber-700 dark:text-amber-400',
        };
    }

    return {
        rating: 'Low',
        badgeClass:
            'border-rose-500/35 bg-rose-500/10 text-rose-700 dark:border-rose-400/30 dark:bg-rose-500/15 dark:text-rose-300',
        textClass: 'text-rose-700 dark:text-rose-400',
    };
}

export function formatExecutionRating(score: number): 'Good' | 'Fair' | 'Low' {
    return formatComplianceTone(score).rating;
}

export interface HrRecoveryFormatted {
    text: string;
    tone: 'drop' | 'rise' | 'neutral';
    colorClass: string;
}

export function formatHrRecovery(
    deltaBpm: number | null | undefined,
    options?: { windowLabel?: string; includeUnit?: boolean },
): HrRecoveryFormatted | null {
    if (
        deltaBpm === null ||
        deltaBpm === undefined ||
        !Number.isFinite(deltaBpm)
    ) {
        return null;
    }

    const rounded = Math.round(deltaBpm);
    const unit = options?.includeUnit === false ? '' : ' bpm';
    const win = options?.windowLabel ? ` (${options.windowLabel})` : '';

    if (rounded > 0) {
        return {
            text: `↓ ${rounded}${unit}${win}`,
            tone: 'drop',
            colorClass: 'text-emerald-600 dark:text-emerald-400',
        };
    }

    if (rounded < 0) {
        return {
            text: `↑ ${Math.abs(rounded)}${unit}${win}`,
            tone: 'rise',
            colorClass: 'text-amber-600 dark:text-amber-400',
        };
    }

    return {
        text: `0${unit}${win}`,
        tone: 'neutral',
        colorClass: 'text-zinc-500 dark:text-zinc-400',
    };
}

function parseCalendarDate(dateStr: string): Date | null {
    const trimmed = dateStr.trim();
    const dateOnlyMatch = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);

    if (dateOnlyMatch) {
        const parsed = new Date(
            Number(dateOnlyMatch[1]),
            Number(dateOnlyMatch[2]) - 1,
            Number(dateOnlyMatch[3]),
        );

        return Number.isNaN(parsed.getTime()) ? null : parsed;
    }

    const localDateTimeMatch =
        /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d+))?)?$/.exec(
            trimmed,
        );

    if (localDateTimeMatch) {
        const ms = localDateTimeMatch[7]
            ? Number(localDateTimeMatch[7].slice(0, 3).padEnd(3, '0'))
            : 0;
        const parsed = new Date(
            Number(localDateTimeMatch[1]),
            Number(localDateTimeMatch[2]) - 1,
            Number(localDateTimeMatch[3]),
            Number(localDateTimeMatch[4]),
            Number(localDateTimeMatch[5]),
            localDateTimeMatch[6] ? Number(localDateTimeMatch[6]) : 0,
            ms,
        );

        return Number.isNaN(parsed.getTime()) ? null : parsed;
    }

    const normalized = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(trimmed)
        ? trimmed.replace(' ', 'T')
        : trimmed;
    const parsed = new Date(normalized);

    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

export function formatShortDate(dateStr: string | null | undefined): string {
    if (!dateStr) {
        return EMPTY_VALUE;
    }

    const parsed = parseCalendarDate(dateStr);

    if (!parsed) {
        return EMPTY_VALUE;
    }

    return shortDateFormatter.format(parsed);
}

export function formatDateWithYear(
    dateStr: string | null | undefined,
    options?: { omitCurrentYear?: boolean },
): string {
    if (!dateStr) {
        return EMPTY_VALUE;
    }

    const parsed = parseCalendarDate(dateStr);

    if (!parsed) {
        return EMPTY_VALUE;
    }

    const short = shortDateFormatter.format(parsed);
    const year = parsed.getFullYear();

    if (options?.omitCurrentYear && year === new Date().getFullYear()) {
        return short;
    }

    return `${short} ${year}`;
}

export function formatRelativeTime(iso: string | null | undefined): string {
    if (!iso) {
        return 'Never';
    }

    const parsed = new Date(iso);

    if (Number.isNaN(parsed.getTime())) {
        return 'Never';
    }

    const diffSeconds = Math.floor((Date.now() - parsed.getTime()) / 1000);

    if (diffSeconds < 60) {
        return 'Just now';
    }

    const diffMinutes = Math.floor(diffSeconds / 60);

    if (diffMinutes < 60) {
        return `${diffMinutes}m ago`;
    }

    const diffHours = Math.floor(diffMinutes / 60);

    if (diffHours < 24) {
        return `${diffHours}h ago`;
    }

    const diffDays = Math.floor(diffHours / 24);

    if (diffDays < 30) {
        return `${diffDays}d ago`;
    }

    return formatShortDate(iso);
}

export function formatTimeOfDay(isoOrLocal: string | null | undefined): string {
    if (!isoOrLocal) {
        return EMPTY_VALUE;
    }

    const trimmed = isoOrLocal.trim();

    if (/^\d{2}:\d{2}(:\d{2})?$/.test(trimmed)) {
        return trimmed.slice(0, 5);
    }

    const hasTimezone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(trimmed);

    if (!hasTimezone) {
        const localDateTimeMatch = /^\d{4}-\d{2}-\d{2}[T ](\d{2}:\d{2})/.exec(
            trimmed,
        );

        if (localDateTimeMatch) {
            return localDateTimeMatch[1];
        }
    }

    const parsed = new Date(trimmed);

    if (Number.isNaN(parsed.getTime())) {
        return EMPTY_VALUE;
    }

    return `${String(parsed.getHours()).padStart(2, '0')}:${String(parsed.getMinutes()).padStart(2, '0')}`;
}
