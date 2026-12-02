import type { HighlightRange, LapItem, StreamPoint } from '@/types/activity';

export interface StartupDottedSeriesResult {
    solidData: Array<number | null>;
    dottedData?: Array<number | null>;
    tooltipValues: Array<number | null>;
    yMin?: number;
    yMax?: number;
}

export interface PaceTelemetrySeriesResult extends StartupDottedSeriesResult {
    yMin: number;
    yMax: number;
}

export function percentileOf(sorted: number[], p: number): number {
    if (sorted.length === 0) {
        return 0;
    }

    const idx = (sorted.length - 1) * p;
    const lo = Math.floor(idx);
    const hi = Math.ceil(idx);

    if (lo === hi) {
        return sorted[lo];
    }

    return sorted[lo] + (idx - lo) * (sorted[hi] - sorted[lo]);
}

export function rollingAverage(
    values: Array<number | null>,
    windowSize: number,
    breakAfterIndices?: ReadonlySet<number>,
): Array<number | null> {
    const half = Math.floor(windowSize / 2);
    const out: Array<number | null> = [];

    for (let i = 0; i < values.length; i += 1) {
        if (values[i] === null) {
            out.push(null);

            continue;
        }

        let sum = 0;
        let count = 0;
        let start = Math.max(0, i - half);
        let end = Math.min(values.length - 1, i + half);

        if (breakAfterIndices && breakAfterIndices.size > 0) {
            for (let k = i - 1; k >= start; k -= 1) {
                if (breakAfterIndices.has(k)) {
                    start = k + 1;
                    break;
                }
            }

            for (let k = i; k < end; k += 1) {
                if (breakAfterIndices.has(k)) {
                    end = k;
                    break;
                }
            }
        }

        for (let j = start; j <= end; j += 1) {
            const v = values[j];

            if (v !== null && Number.isFinite(v)) {
                sum += v;
                count += 1;
            }
        }

        out.push(count > 0 ? Number((sum / count).toFixed(1)) : null);
    }

    return out;
}

function roundDecimal(value: number, decimals = 3): number {
    const factor = 10 ** decimals;

    return Math.round(value * factor) / factor;
}

function roundStepDown(value: number, step: number): number {
    return roundDecimal(Math.floor(value / step) * step, 4);
}

function roundStepUp(value: number, step: number): number {
    return roundDecimal(Math.ceil(value / step) * step, 4);
}

/**
 * Clamp out-of-range dotted startup values slightly inside [yMin, yMax] so the
 * dotted line remains cleanly visible along the chart edge without clipping or
 * hiding behind the axis border, while keeping the Y-axis bounds unbiased.
 */
function clampToChartEdge(value: number, yMin: number, yMax: number): number {
    const span = yMax - yMin;
    const inset = span > 0 ? span * 0.015 : 0;
    const lo = yMin + inset;
    const hi = yMax - inset;

    if (value < lo) {
        return roundDecimal(lo, 3);
    }

    if (value > hi) {
        return roundDecimal(hi, 3);
    }

    return value;
}

/**
 * Build pace telemetry data with unbiased steady Y-axis bounds and a connected
 * dotted startup line for excluded early ramp-up / GNSS overshoot samples.
 */
export function buildPaceTelemetrySeries(params: {
    times: number[];
    speeds: Array<number | null>;
    paceSecondsFromMps: (mps: number) => number | null;
    isImperial: boolean;
    startupWindowSeconds?: number;
    minDurationSeconds?: number;
    breakAfterIndices?: ReadonlySet<number>;
}): PaceTelemetrySeriesResult {
    const {
        times,
        speeds,
        paceSecondsFromMps,
        isImperial,
        startupWindowSeconds = 15,
        minDurationSeconds = 90,
        breakAfterIndices,
    } = params;

    const minPaceBound = isImperial ? 190 : 120;
    const maxPaceBound = isImperial ? 1440 : 900;
    const maxStartupPaceBound = isImperial ? 5400 : 3600;

    const lastTime = times.length > 0 ? times[times.length - 1] : 0;
    const skipStartup = lastTime > minDurationSeconds;

    const steadyRawPace: Array<number | null> = speeds.map((speed) => {
        if (speed === null || speed <= 0.6) {
            return null;
        }

        const secPerUnit = paceSecondsFromMps(speed);

        if (secPerUnit === null) {
            return null;
        }

        return secPerUnit >= minPaceBound && secPerUnit <= maxPaceBound
            ? Math.round(secPerUnit)
            : null;
    });

    // For early startup points, also retain slower moving speeds (> 0.25 m/s) so
    // walk-to-run / treadmill starts show as a dotted ramp instead of a gap.
    const startupRawPace: Array<number | null> = speeds.map((speed, idx) => {
        if (!skipStartup || times[idx] > startupWindowSeconds) {
            return steadyRawPace[idx];
        }

        if (speed === null || speed <= 0.25) {
            return null;
        }

        const secPerUnit = paceSecondsFromMps(speed);

        if (secPerUnit === null) {
            return null;
        }

        return secPerUnit >= minPaceBound && secPerUnit <= maxStartupPaceBound
            ? Math.round(secPerUnit)
            : null;
    });

    const stablePaces = steadyRawPace
        .filter((val, idx): val is number => {
            if (val === null) {
                return false;
            }

            return !skipStartup || times[idx] > startupWindowSeconds;
        })
        .sort((a, b) => a - b);

    const defaultFast = isImperial ? 385 : 240;
    const defaultSlow = isImperial ? 770 : 480;
    const p02 =
        stablePaces.length > 5
            ? percentileOf(stablePaces, 0.02)
            : (stablePaces[0] ?? defaultFast);
    const p98 =
        stablePaces.length > 5
            ? percentileOf(stablePaces, 0.98)
            : (stablePaces[stablePaces.length - 1] ?? defaultSlow);

    const yMin = Math.max(minPaceBound, Math.floor((p02 - 15) / 15) * 15);
    const yMax = Math.max(
        yMin + 15,
        Math.min(maxPaceBound, Math.ceil((p98 + 20) / 15) * 15),
    );

    let lastStartupOutlierIdx = -1;

    if (skipStartup) {
        for (let i = 0; i < times.length; i += 1) {
            if (times[i] > startupWindowSeconds) {
                break;
            }

            const val = startupRawPace[i];

            if (val !== null && (val > yMax || val < yMin)) {
                lastStartupOutlierIdx = i;
            }
        }
    }

    const cleanedSolid = steadyRawPace.map((val, idx) => {
        if (idx <= lastStartupOutlierIdx || val === null) {
            return null;
        }

        return Math.max(yMin, Math.min(yMax, val));
    });
    const smoothedSolid = rollingAverage(cleanedSolid, 3, breakAfterIndices);

    if (lastStartupOutlierIdx >= 0) {
        const bridgeIdx = smoothedSolid.findIndex(
            (val, idx) => idx > lastStartupOutlierIdx && val !== null,
        );

        if (bridgeIdx !== -1) {
            const dottedData: Array<number | null> = times.map((_, idx) => {
                if (idx <= lastStartupOutlierIdx) {
                    const val = startupRawPace[idx];

                    return val !== null
                        ? clampToChartEdge(val, yMin, yMax)
                        : null;
                }

                if (idx === bridgeIdx) {
                    return smoothedSolid[bridgeIdx];
                }

                return null;
            });

            const tooltipValues: Array<number | null> = times.map((_, idx) =>
                idx <= lastStartupOutlierIdx
                    ? startupRawPace[idx]
                    : smoothedSolid[idx],
            );

            return {
                solidData: smoothedSolid,
                dottedData,
                tooltipValues,
                yMin,
                yMax,
            };
        }
    }

    const fallbackSolid = rollingAverage(
        steadyRawPace.map((val) =>
            val !== null ? Math.max(yMin, Math.min(yMax, val)) : null,
        ),
        3,
        breakAfterIndices,
    );

    return {
        solidData: fallbackSolid,
        tooltipValues: fallbackSolid,
        yMin,
        yMax,
    };
}

/**
 * Separate early startup ramp-up / sensor-lock outliers into a connected dotted
 * startup series while deriving clean, unbiased Y-axis bounds from steady data.
 */
export function buildStartupGatedTelemetrySeries(params: {
    times: number[];
    values: Array<number | null>;
    step: number;
    minMargin: number;
    excludeZero?: boolean;
    minFloor?: number;
    startupWindowSeconds?: number;
    minDurationSeconds?: number;
}): StartupDottedSeriesResult {
    const {
        times,
        values,
        step,
        minMargin,
        excludeZero = true,
        minFloor = 0,
        startupWindowSeconds = 15,
        minDurationSeconds = 90,
    } = params;

    const lastTime = times.length > 0 ? times[times.length - 1] : 0;
    const skipStartup = lastTime > minDurationSeconds;

    const stableValues: number[] = [];

    for (let i = 0; i < values.length; i += 1) {
        const val = values[i];

        if (val === null || !Number.isFinite(val)) {
            continue;
        }

        if (excludeZero && val <= 0) {
            continue;
        }

        if (skipStartup && times[i] <= startupWindowSeconds) {
            continue;
        }

        stableValues.push(val);
    }

    if (stableValues.length <= 5) {
        return {
            solidData: values,
            tooltipValues: values,
        };
    }

    stableValues.sort((a, b) => a - b);

    const stableMin = stableValues[0];
    const stableMax = stableValues[stableValues.length - 1];
    const p02 = percentileOf(stableValues, 0.02);
    const p98 = percentileOf(stableValues, 0.98);

    const stableSpan = Math.max(stableMax - stableMin, step);
    const yMin = Math.max(
        minFloor,
        roundStepDown(stableMin - stableSpan * 0.05, step),
    );
    const rawYMax = roundStepUp(stableMax + stableSpan * 0.05, step);
    const yMax = rawYMax > yMin ? rawYMax : roundDecimal(yMin + step, 4);

    const coreSpan = Math.max(p98 - p02, minMargin);
    const coreMargin = Math.max(coreSpan * 0.25, minMargin);
    const loCore = p02 - coreMargin;
    const hiCore = p98 + coreMargin;

    let lastStartupOutlierIdx = -1;

    if (skipStartup) {
        for (let i = 0; i < values.length; i += 1) {
            if (times[i] > startupWindowSeconds) {
                break;
            }

            const val = values[i];

            if (val === null || !Number.isFinite(val)) {
                continue;
            }

            const isOutlier =
                (excludeZero && val <= 0) ||
                val < yMin ||
                val > yMax ||
                val < loCore ||
                val > hiCore;

            if (isOutlier) {
                lastStartupOutlierIdx = i;
            }
        }
    }

    const solidData: Array<number | null> = values.map((val, idx) => {
        if (idx <= lastStartupOutlierIdx) {
            return null;
        }

        if (val === null || !Number.isFinite(val)) {
            return null;
        }

        if (excludeZero && val <= 0) {
            return null;
        }

        return val;
    });

    const tooltipValues: Array<number | null> = values.map((val) =>
        val !== null && Number.isFinite(val) ? val : null,
    );

    if (lastStartupOutlierIdx >= 0) {
        const bridgeIdx = solidData.findIndex(
            (val, idx) => idx > lastStartupOutlierIdx && val !== null,
        );

        if (bridgeIdx !== -1) {
            const dottedData: Array<number | null> = values.map((val, idx) => {
                if (idx <= lastStartupOutlierIdx) {
                    if (val === null || !Number.isFinite(val)) {
                        return null;
                    }

                    return clampToChartEdge(val, yMin, yMax);
                }

                if (idx === bridgeIdx) {
                    return solidData[bridgeIdx];
                }

                return null;
            });

            return {
                solidData,
                dottedData,
                tooltipValues,
                yMin,
                yMax,
            };
        }

        return {
            solidData: values,
            tooltipValues,
        };
    }

    return {
        solidData,
        tooltipValues,
        yMin,
        yMax,
    };
}

export interface IntensityStyle {
    label: string;
    badgeClass: string;
    barClass: string;
    dotClass: string;
}

export function intensityStyle(raw: string | null | undefined): IntensityStyle {
    const normalized = (raw ?? '').trim().toLowerCase();

    if (normalized === 'warmup' || normalized === 'warm_up') {
        return {
            label: 'Warmup',
            badgeClass:
                'border-amber-500/30 bg-amber-500/12 text-amber-700 dark:border-amber-400/30 dark:bg-amber-500/15 dark:text-amber-300',
            barClass:
                'bg-amber-500/85 hover:bg-amber-500 dark:bg-amber-400/80 dark:hover:bg-amber-400',
            dotClass: 'bg-amber-500',
        };
    }

    if (normalized === 'sprint' || normalized === 'interval') {
        return {
            label: normalized === 'sprint' ? 'Sprint' : 'Interval',
            badgeClass:
                'border-rose-500/30 bg-rose-500/12 text-rose-700 dark:border-rose-400/30 dark:bg-rose-500/15 dark:text-rose-300',
            barClass:
                'bg-rose-500/85 hover:bg-rose-500 dark:bg-rose-500/85 dark:hover:bg-rose-400',
            dotClass: 'bg-rose-500',
        };
    }

    if (normalized === 'active') {
        return {
            label: 'Active',
            badgeClass:
                'border-emerald-500/30 bg-emerald-500/12 text-emerald-700 dark:border-emerald-400/30 dark:bg-emerald-500/15 dark:text-emerald-300',
            barClass:
                'bg-emerald-500/85 hover:bg-emerald-500 dark:bg-emerald-500/85 dark:hover:bg-emerald-400',
            dotClass: 'bg-emerald-500',
        };
    }

    if (normalized === 'rest' || normalized === 'recovery') {
        return {
            label: normalized === 'rest' ? 'Rest' : 'Recovery',
            badgeClass:
                'border-sky-500/30 bg-sky-500/12 text-sky-700 dark:border-sky-400/30 dark:bg-sky-500/15 dark:text-sky-300',
            barClass:
                'bg-sky-500/75 hover:bg-sky-500 dark:bg-sky-400/75 dark:hover:bg-sky-400',
            dotClass: 'bg-sky-500',
        };
    }

    if (normalized === 'cooldown' || normalized === 'cool_down') {
        return {
            label: 'Cooldown',
            badgeClass:
                'border-indigo-500/30 bg-indigo-500/12 text-indigo-700 dark:border-indigo-400/30 dark:bg-indigo-500/15 dark:text-indigo-300',
            barClass:
                'bg-indigo-500/85 hover:bg-indigo-500 dark:bg-indigo-400/80 dark:hover:bg-indigo-400',
            dotClass: 'bg-indigo-500',
        };
    }

    const fallback = raw
        ? raw.charAt(0).toUpperCase() + raw.slice(1).toLowerCase()
        : 'Step';

    return {
        label: fallback,
        badgeClass:
            'border-zinc-400/30 bg-zinc-500/10 text-zinc-700 dark:border-zinc-600/40 dark:bg-zinc-700/40 dark:text-zinc-300',
        barClass:
            'bg-zinc-500/75 hover:bg-zinc-500 dark:bg-zinc-500 dark:hover:bg-zinc-400',
        dotClass: 'bg-zinc-500',
    };
}

export interface TrailDifficultyMeta {
    tier: number;
    label: string;
    hex: string;
    badgeClass: string;
}

export const TRAIL_DIFFICULTY_TIERS: Record<number, TrailDifficultyMeta> = {
    0: {
        tier: 0,
        label: 'Access / Road',
        hex: '#a1a1aa',
        badgeClass:
            'bg-zinc-500/10 text-zinc-600 border-zinc-400/25 dark:bg-zinc-700/40 dark:text-zinc-300 dark:border-zinc-600/40',
    },
    1: {
        tier: 1,
        label: 'Green',
        hex: '#10b981',
        badgeClass:
            'bg-emerald-500/12 text-emerald-700 border-emerald-500/25 dark:bg-emerald-500/15 dark:text-emerald-300 dark:border-emerald-400/30',
    },
    2: {
        tier: 2,
        label: 'Green–Blue',
        hex: '#14b8a6',
        badgeClass:
            'bg-teal-500/12 text-teal-700 border-teal-500/25 dark:bg-teal-500/15 dark:text-teal-300 dark:border-teal-400/30',
    },
    3: {
        tier: 3,
        label: 'Blue',
        hex: '#3b82f6',
        badgeClass:
            'bg-blue-500/12 text-blue-700 border-blue-500/25 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-400/30',
    },
    4: {
        tier: 4,
        label: 'Black',
        hex: '#27272a',
        badgeClass:
            'bg-zinc-900/12 text-zinc-900 border-zinc-900/30 dark:bg-zinc-100/15 dark:text-zinc-100 dark:border-zinc-300/35',
    },
    5: {
        tier: 5,
        label: 'Double-Black',
        hex: '#f43f5e',
        badgeClass:
            'bg-rose-500/12 text-rose-700 border-rose-500/25 dark:bg-rose-500/15 dark:text-rose-300 dark:border-rose-400/30',
    },
};

export function trailDifficultyMeta(
    tier: number | null | undefined,
): TrailDifficultyMeta {
    const rounded =
        tier !== null && tier !== undefined && Number.isFinite(tier)
            ? Math.round(tier)
            : -1;

    return (
        TRAIL_DIFFICULTY_TIERS[rounded] ?? {
            tier: -1,
            label: 'Unknown',
            hex: '#a1a1aa',
            badgeClass:
                'bg-zinc-500/10 text-zinc-600 border-zinc-400/25 dark:bg-zinc-700/40 dark:text-zinc-300 dark:border-zinc-600/40',
        }
    );
}

export function pickLapNumber(lap: LapItem, keys: string[]): number | null {
    for (const key of keys) {
        const value = lap[key];

        if (typeof value === 'number' && Number.isFinite(value)) {
            return value;
        }
    }

    return null;
}

export function pickLapString(lap: LapItem, keys: string[]): string | null {
    for (const key of keys) {
        const value = lap[key];

        if (typeof value === 'string' && value.trim().length > 0) {
            return value.trim();
        }
    }

    return null;
}

export function findNearestSeriesIndexByTime(
    series: StreamPoint[],
    targetTime: number,
    maxOvershootSeconds?: number,
): number | null {
    const len = series.length;

    if (len === 0 || !Number.isFinite(targetTime)) {
        return null;
    }

    if (maxOvershootSeconds !== undefined) {
        const firstTime = series[0].time;
        const lastTime = series[len - 1].time;

        if (
            targetTime < firstTime - maxOvershootSeconds ||
            targetTime > lastTime + maxOvershootSeconds
        ) {
            return null;
        }
    }

    let bestIndex = 0;
    let bestDelta = Math.abs(series[0].time - targetTime);

    for (let i = 1; i < len; i += 1) {
        const delta = Math.abs(series[i].time - targetTime);

        if (delta < bestDelta) {
            bestDelta = delta;
            bestIndex = i;
        }
    }

    return bestIndex;
}

export function findSeriesIndexBoundsByTime(
    series: StreamPoint[],
    startTime: number,
    endTime: number,
    maxOvershootSeconds = 180,
): { startIndex: number; endIndex: number } | null {
    const len = series.length;

    if (len < 2 || !Number.isFinite(startTime) || !Number.isFinite(endTime)) {
        return null;
    }

    const loTime = Math.min(startTime, endTime);
    const hiTime = Math.max(startTime, endTime);

    let firstInRange: number | null = null;
    let lastInRange: number | null = null;

    for (let i = 0; i < len; i += 1) {
        const t = series[i].time;

        if (t >= loTime && t <= hiTime) {
            if (firstInRange === null) {
                firstInRange = i;
            }

            lastInRange = i;
        }
    }

    let startIndex =
        firstInRange ??
        findNearestSeriesIndexByTime(series, loTime, maxOvershootSeconds);
    let endIndex =
        lastInRange ??
        findNearestSeriesIndexByTime(series, hiTime, maxOvershootSeconds);

    if (startIndex === null || endIndex === null) {
        return null;
    }

    if (startIndex > endIndex) {
        const tmp = startIndex;
        startIndex = endIndex;
        endIndex = tmp;
    }

    if (startIndex === endIndex) {
        if (endIndex < len - 1) {
            endIndex += 1;
        } else if (startIndex > 0) {
            startIndex -= 1;
        }
    }

    return { startIndex, endIndex };
}

export function widenAxisBounds(
    minVal: number,
    maxVal: number,
    targets: Array<{ low: number | null; high: number | null }>,
    options: {
        pad: number;
        roundStep?: number;
        clampMin?: number;
        clampMax?: number;
    },
): { min: number; max: number } {
    const targetLows: number[] = [];
    const targetHighs: number[] = [];

    for (const target of targets) {
        if (target.low !== null && Number.isFinite(target.low)) {
            targetLows.push(target.low);
        }

        if (target.high !== null && Number.isFinite(target.high)) {
            targetHighs.push(target.high);
        }
    }

    if (targetLows.length === 0 && targetHighs.length === 0) {
        return { min: minVal, max: maxVal };
    }

    const step =
        options.roundStep !== undefined && options.roundStep > 0
            ? options.roundStep
            : null;

    let nextMin = minVal;
    let nextMax = maxVal;

    if (targetLows.length > 0) {
        const paddedMin = Math.min(...targetLows) - options.pad;
        const snappedMin = step
            ? Math.floor(paddedMin / step) * step
            : paddedMin;
        nextMin = Math.min(nextMin, snappedMin);

        if (options.clampMin !== undefined) {
            nextMin = Math.max(options.clampMin, nextMin);
        }
    }

    if (targetHighs.length > 0) {
        const paddedMax = Math.max(...targetHighs) + options.pad;
        const snappedMax = step
            ? Math.ceil(paddedMax / step) * step
            : paddedMax;
        nextMax = Math.max(nextMax, snappedMax);

        if (options.clampMax !== undefined) {
            nextMax = Math.min(options.clampMax, nextMax);
        }
    }

    return { min: nextMin, max: nextMax };
}

export function resolveRangeFromTimes(
    series: StreamPoint[],
    startTime: number,
    endTime: number,
    label: string,
): HighlightRange | null {
    const bounds = findSeriesIndexBoundsByTime(series, startTime, endTime);

    if (!bounds) {
        return null;
    }

    let startDistance: number | null = null;
    let endDistance: number | null = null;

    for (let i = bounds.startIndex; i <= bounds.endIndex; i += 1) {
        const dist = series[i].distance;

        if (dist !== null && Number.isFinite(dist)) {
            if (startDistance === null) {
                startDistance = dist;
            }

            endDistance = dist;
        }
    }

    if (
        startDistance === null ||
        endDistance === null ||
        endDistance <= startDistance
    ) {
        const distPoints = series.filter(
            (pt): pt is StreamPoint & { distance: number } =>
                pt.distance !== null && Number.isFinite(pt.distance),
        );
        const startIdx = findNearestSeriesIndexByTime(distPoints, startTime);
        const endIdx = findNearestSeriesIndexByTime(distPoints, endTime);

        if (startIdx !== null && endIdx !== null) {
            const d1 = distPoints[startIdx].distance;
            const d2 = distPoints[endIdx].distance;

            if (d2 > d1) {
                startDistance = d1;
                endDistance = d2;
            }
        }
    }

    if (
        startDistance === null ||
        endDistance === null ||
        endDistance <= startDistance
    ) {
        return null;
    }

    return {
        startDistance,
        endDistance,
        label,
    };
}
