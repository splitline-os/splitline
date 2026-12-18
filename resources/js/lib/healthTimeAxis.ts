export const DAY_MS = 24 * 60 * 60 * 1000;

export const UTC_MONTH_ABBR = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
] as const;

const DAILY_ALL_DAYS_MAX_SPAN = 7;
const COMPACT_ALL_DAYS_MAX_SPAN = 4;
const DAY_MODE_MAX_SPAN = 145;
const MONTH_MODE_MAX_SPAN = 1200;
const MONTH_JANUARY_YEAR_MIN_SPAN = 300;
const MONTH_BARE_YEAR_MIN_SPAN = 460;
const WEEKLY_MONTH_MODE_MIN_POINTS = 60;
const WEEKLY_YEAR_ONLY_MIN_SPAN_DAYS = 1200;

export interface AxisTickOptions {
    /** Reduce tick density for narrow/mobile chart containers (< 520px). */
    compact?: boolean;
}

export interface TimeAxisTicks {
    customValues: number[];
    formatter: (value: number) => string;
}

export interface WeeklyCategoryAxisTicks {
    categories: string[];
    interval: (index: number) => boolean;
    formatter: (value: string) => string;
}

export function formatUtcDayMonth(date: Date): string {
    return `${date.getUTCDate()} ${UTC_MONTH_ABBR[date.getUTCMonth()]}`;
}

export function formatUtcMonthYear(date: Date): string {
    return `${UTC_MONTH_ABBR[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function formatUtcFullDate(date: Date): string {
    return `${date.getUTCDate()} ${UTC_MONTH_ABBR[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function formatUtcDateWindow(startMs: number, endMs: number): string {
    const startDate = new Date(startMs);
    const endDate = new Date(endMs);

    if (startDate.getUTCFullYear() === endDate.getUTCFullYear()) {
        return `${formatUtcDayMonth(startDate)} – ${formatUtcFullDate(endDate)}`;
    }

    return `${formatUtcFullDate(startDate)} – ${formatUtcFullDate(endDate)}`;
}

export function buildTimeAxisTicks(
    startMs: number,
    endMs: number,
    options: AxisTickOptions = {},
): TimeAxisTicks {
    const compact = options.compact ?? false;
    const maxDayTicks = compact ? 4 : 7;
    const maxMonthTicks = compact ? 5 : 7;
    const maxYearTicks = compact ? 5 : 8;
    const spanDays = Math.max(0, Math.round((endMs - startMs) / DAY_MS));
    const values: number[] = [];
    let mode: 'day' | 'month' | 'year' = 'day';

    if (spanDays <= DAILY_ALL_DAYS_MAX_SPAN) {
        if (!compact || spanDays <= COMPACT_ALL_DAYS_MAX_SPAN) {
            for (let day = 0; day <= spanDays; day++) {
                values.push(startMs + day * DAY_MS);
            }
        } else {
            const stepDays = 2;
            const count = Math.floor(spanDays / stepDays) + 1;
            const usedSpan = (count - 1) * stepDays;
            const leftPadDays = Math.floor((spanDays - usedSpan) / 2);

            for (let idx = 0; idx < count; idx++) {
                values.push(startMs + (leftPadDays + idx * stepDays) * DAY_MS);
            }
        }
    } else if (spanDays <= DAY_MODE_MAX_SPAN) {
        const candidates = [2, 3, 4, 5, 7, 10, 14, 21, 28, 35, 42];
        let stepDays = candidates[candidates.length - 1];

        for (const step of candidates) {
            if (Math.floor(spanDays / step) + 1 <= maxDayTicks) {
                stepDays = step;
                break;
            }
        }

        const count = Math.floor(spanDays / stepDays) + 1;
        const usedSpan = (count - 1) * stepDays;
        const leftPadDays = Math.floor((spanDays - usedSpan) / 2);

        for (let idx = 0; idx < count; idx++) {
            values.push(startMs + (leftPadDays + idx * stepDays) * DAY_MS);
        }
    } else if (spanDays <= MONTH_MODE_MAX_SPAN) {
        mode = 'month';
        const startDate = new Date(startMs);
        const endDate = new Date(endMs);
        const totalMonths =
            (endDate.getUTCFullYear() - startDate.getUTCFullYear()) * 12 +
            (endDate.getUTCMonth() - startDate.getUTCMonth());
        const monthSteps = [1, 2, 3, 4, 6];
        let monthStep = 6;

        for (const step of monthSteps) {
            if (Math.ceil((totalMonths + 1) / step) <= maxMonthTicks) {
                monthStep = step;
                break;
            }
        }

        const startYear = startDate.getUTCFullYear();
        let monthOffset =
            Math.floor(startDate.getUTCMonth() / monthStep) * monthStep;
        let ts = Date.UTC(startYear, monthOffset, 1);

        while (ts < startMs) {
            monthOffset += monthStep;
            ts = Date.UTC(startYear, monthOffset, 1);
        }

        while (ts <= endMs) {
            values.push(ts);
            monthOffset += monthStep;
            ts = Date.UTC(startYear, monthOffset, 1);
        }
    } else {
        mode = 'year';
        const startYear = new Date(startMs).getUTCFullYear();
        const endYear = new Date(endMs).getUTCFullYear();
        const totalYears = endYear - startYear;
        const yearSteps = [1, 2, 5, 10];
        let yearStep = 10;

        for (const step of yearSteps) {
            if (Math.ceil((totalYears + 1) / step) <= maxYearTicks) {
                yearStep = step;
                break;
            }
        }

        let year = Math.ceil(startYear / yearStep) * yearStep;

        while (Date.UTC(year, 0, 1) < startMs) {
            year += yearStep;
        }

        while (Date.UTC(year, 0, 1) <= endMs) {
            values.push(Date.UTC(year, 0, 1));
            year += yearStep;
        }
    }

    if (values.length === 0) {
        values.push(startMs);
    }

    const labelByTimestamp = new Map<number, string>();
    const years = new Set(values.map((ts) => new Date(ts).getUTCFullYear()));
    const multiYear = years.size > 1;
    const windowCrossesYear =
        new Date(startMs).getUTCFullYear() !== new Date(endMs).getUTCFullYear();
    let previousYear: number | null = null;

    for (let idx = 0; idx < values.length; idx++) {
        const ts = values[idx];
        const date = new Date(ts);
        const day = date.getUTCDate();
        const month = UTC_MONTH_ABBR[date.getUTCMonth()];
        const year = date.getUTCFullYear();
        const yearChanged = previousYear !== null && year !== previousYear;
        previousYear = year;

        if (mode === 'year') {
            labelByTimestamp.set(ts, String(year));
        } else if (mode === 'month') {
            if (
                date.getUTCMonth() === 0 &&
                (multiYear ||
                    windowCrossesYear ||
                    spanDays > MONTH_JANUARY_YEAR_MIN_SPAN)
            ) {
                labelByTimestamp.set(
                    ts,
                    spanDays > MONTH_BARE_YEAR_MIN_SPAN
                        ? String(year)
                        : `${month}\n${year}`,
                );
            } else if (idx === 0 && (multiYear || windowCrossesYear)) {
                labelByTimestamp.set(ts, `${month}\n${year}`);
            } else {
                labelByTimestamp.set(ts, month);
            }
        } else {
            const showYear =
                yearChanged || (idx === 0 && !multiYear && windowCrossesYear);

            labelByTimestamp.set(
                ts,
                showYear ? `${day} ${month}\n${year}` : `${day} ${month}`,
            );
        }
    }

    return {
        customValues: values,
        formatter: (value: number) => labelByTimestamp.get(value) ?? '',
    };
}

export function buildWeeklyCategoryAxisTicks(
    timestamps: Array<number | null>,
    fallbackKeys: string[],
    options: AxisTickOptions = {},
): WeeklyCategoryAxisTicks {
    const count = timestamps.length;
    const compact = options.compact ?? false;
    const useMonthLabels = count > WEEKLY_MONTH_MODE_MIN_POINTS;
    const maxTicks = compact ? (useMonthLabels ? 5 : 4) : 7;

    // Guarantee unique category keys so ECharts never merges distinct weeks.
    const categories = timestamps.map((ts, idx) => {
        const base =
            ts !== null
                ? new Date(ts).toISOString().slice(0, 10)
                : fallbackKeys[idx] || String(idx);

        return `${idx}:${base}`;
    });

    if (count === 0) {
        return {
            categories,
            interval: () => false,
            formatter: () => '',
        };
    }

    const selectedIndices: number[] = [];

    if (count <= maxTicks) {
        for (let idx = 0; idx < count; idx++) {
            selectedIndices.push(idx);
        }
    } else {
        const span = count - 1;
        const step = Math.floor(span / maxTicks) + 1;
        const tickCount = Math.floor(span / step) + 1;
        const usedSpan = (tickCount - 1) * step;
        const leftPad = Math.floor((span - usedSpan) / 2);

        for (let i = 0; i < tickCount; i++) {
            selectedIndices.push(leftPad + i * step);
        }
    }

    const selectedSet = new Set<number>(selectedIndices);
    const selectedEntries = selectedIndices.map((idx) => {
        const ts = timestamps[idx];
        const date = ts !== null ? new Date(ts) : null;

        return {
            idx,
            key: categories[idx],
            ts,
            date,
            day: date ? date.getUTCDate() : null,
            month: date ? UTC_MONTH_ABBR[date.getUTCMonth()] : null,
            year: date ? date.getUTCFullYear() : null,
            fallback: fallbackKeys[idx] ?? '',
        };
    });

    const validYears = new Set<number>();

    for (const entry of selectedEntries) {
        if (entry.year !== null) {
            validYears.add(entry.year);
        }
    }

    const multiYear = validYears.size > 1;
    const firstValidTs = timestamps.find((ts): ts is number => ts !== null);
    let lastValidTs: number | undefined;

    for (let idx = count - 1; idx >= 0; idx--) {
        const ts = timestamps[idx];

        if (ts !== null) {
            lastValidTs = ts;
            break;
        }
    }

    const totalSpanDays =
        firstValidTs !== undefined && lastValidTs !== undefined
            ? Math.max(0, Math.round((lastValidTs - firstValidTs) / DAY_MS))
            : 0;
    const windowCrossesYear =
        firstValidTs !== undefined &&
        lastValidTs !== undefined &&
        new Date(firstValidTs).getUTCFullYear() !==
            new Date(lastValidTs).getUTCFullYear();

    const allDistinctYears =
        selectedEntries.length > 0 &&
        validYears.size ===
            selectedEntries.filter((entry) => entry.year !== null).length;
    const useYearOnlyLabels =
        useMonthLabels &&
        totalSpanDays > WEEKLY_YEAR_ONLY_MIN_SPAN_DAYS &&
        allDistinctYears;

    // Detect if any short label repeats across multiple years (e.g. sparse multi-year weekly data)
    // or if a month+year repeats in month mode.
    const yearsByDayMonth = new Map<string, Set<number>>();
    const monthYearCounts = new Map<string, number>();

    for (const entry of selectedEntries) {
        if (entry.day !== null && entry.month !== null && entry.year !== null) {
            const dm = `${entry.day} ${entry.month}`;
            const yearSet = yearsByDayMonth.get(dm) ?? new Set<number>();
            yearSet.add(entry.year);
            yearsByDayMonth.set(dm, yearSet);

            const my = `${entry.month} ${entry.year}`;
            monthYearCounts.set(my, (monthYearCounts.get(my) ?? 0) + 1);
        }
    }

    const labelByKey = new Map<string, string>();
    let previousYear: number | null = null;

    for (let pos = 0; pos < selectedEntries.length; pos++) {
        const entry = selectedEntries[pos];

        if (entry.day === null || entry.month === null || entry.year === null) {
            labelByKey.set(entry.key, entry.fallback);
            continue;
        }

        const yearChanged =
            previousYear !== null && entry.year !== previousYear;
        previousYear = entry.year;

        if (useYearOnlyLabels) {
            labelByKey.set(entry.key, String(entry.year));
        } else if (useMonthLabels) {
            const monthYearKey = `${entry.month} ${entry.year}`;
            const duplicateMonthYear =
                (monthYearCounts.get(monthYearKey) ?? 0) > 1;

            if (duplicateMonthYear) {
                labelByKey.set(
                    entry.key,
                    `${entry.day} ${entry.month}\n${entry.year}`,
                );
            } else if (
                yearChanged ||
                (pos === 0 && (multiYear || windowCrossesYear))
            ) {
                labelByKey.set(entry.key, `${entry.month}\n${entry.year}`);
            } else {
                labelByKey.set(entry.key, entry.month);
            }
        } else {
            const dayMonth = `${entry.day} ${entry.month}`;
            const collidesAcrossYears =
                (yearsByDayMonth.get(dayMonth)?.size ?? 0) > 1;
            const showYear =
                yearChanged ||
                collidesAcrossYears ||
                (pos === 0 && (multiYear || windowCrossesYear));

            labelByKey.set(
                entry.key,
                showYear ? `${dayMonth}\n${entry.year}` : dayMonth,
            );
        }
    }

    return {
        categories,
        interval: (index: number) => selectedSet.has(index),
        formatter: (value: string) => labelByKey.get(value) ?? '',
    };
}
