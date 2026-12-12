import { formatDurationClock } from '@/lib/format';
import type { ActivityEventItem, StreamPoint } from '@/types/activity';

export type StreamXAxisMode = 'distance' | 'recorded' | 'elapsed';

export type NonElapsedStreamXAxisMode = Exclude<StreamXAxisMode, 'elapsed'>;

export interface StreamPauseGap {
    /** Index of the last recorded sample before the pause. */
    beforeIndex: number;
    /** Index of the first recorded sample after the pause. */
    afterIndex: number;
    /** Elapsed seconds when the pause began. */
    startElapsed: number;
    /** Elapsed seconds when the pause ended. */
    endElapsed: number;
    /** Pause duration in seconds. */
    durationSeconds: number;
    /** Cumulative recorded (active) time in seconds at the pause boundary. */
    recordedTime: number;
    /** Distance in meters at the pause boundary, if available. */
    distanceMeters: number | null;
    /** Whether derived from explicit FIT timer events or inferred from a timestamp gap. */
    source: 'event' | 'gap';
}

export interface StreamPauseAnalysis {
    recordedTimes: number[];
    pauses: StreamPauseGap[];
    totalPausedSeconds: number;
    pauseBreakAfterIndices: Set<number>;
    /** Internal raw pause intervals retained so `buildStreamAxisProjection` never re-extracts them. */
    rawPauses: Array<{ start: number; end: number; source: 'event' | 'gap' }>;
}

export interface StreamAxisProjection {
    mode: StreamXAxisMode;
    /** Whether the series contains any finite positive distance values. */
    hasDistance: boolean;
    /** Monotonic numeric X-coordinate for every sample index in `series`. */
    xValues: number[];
    /** Cumulative recorded (active) seconds for every sample index in `series`. */
    recordedTimes: number[];
    /** Elapsed seconds (`pt.time`) for every sample index in `series`. */
    elapsedTimes: number[];
    /** Axis domain minimum (in display units for distance, seconds for time). */
    min: number;
    /** Axis domain maximum (in display units for distance, seconds for time). */
    max: number;
    /** Suggested clean tick interval for time axes (undefined for auto distance ticks). */
    tickInterval: number | undefined;
    /** Visual pause gaps (duration >= 10s, or fallback timestamp gaps). */
    pauses: StreamPauseGap[];
    /** Sum of all pause durations (including short micro-pauses) subtracted from elapsed time. */
    totalPausedSeconds: number;
    /** Set of `beforeIndex` positions where a visual pause separates `i` and `i + 1`. */
    pauseBreakAfterIndices: Set<number>;
    /** Convert an elapsed timestamp to an X-axis value in the active mode. */
    xForElapsedTime: (
        elapsedSeconds: number,
        maxOvershootSeconds?: number,
    ) => number | null;
    /** Return the X-axis value for a sample index. */
    xForIndex: (index: number) => number;
    /** Resolve a hovered X-axis value to a series index, or null when inside an elapsed pause gap. */
    resolveIndexForX: (x: number, snapOutsidePause?: boolean) => number | null;
    /** Return the pause gap containing `x` (only applicable in elapsed mode). */
    findPauseAtX: (x: number) => StreamPauseGap | null;
    /** Return the visual X coordinate (or [startX, endX] band) for a pause gap in the active mode. */
    pausePosition: (pause: StreamPauseGap) => {
        x: number;
        startX: number;
        endX: number;
    };
    /** Format an X-axis tick or tooltip header value. */
    formatAxisTick: (x: number) => string;
    /** Format a detailed tooltip header for an X-axis coordinate (and optional resolved sample index). */
    formatTooltipHeader: (x: number, sampleIndex: number | null) => string;
    /**
     * Project a parallel array of Y values onto `[x, y]` tuples for ECharts `value` axes.
     *
     * Sparse internal `null` values are omitted so sensor dropouts bridge cleanly (unless
     * `keepInternalNulls: true`). In `elapsed` mode, real pause gaps receive explicit `[x, null]`
     * separators (unless `breakAtPauses: false`) so `connectNulls: false` cleanly breaks both
     * lines and area fills across stops.
     */
    toLineData: (
        values: Array<number | null>,
        options?: {
            breakAtPauses?: boolean;
            keepInternalNulls?: boolean;
        },
    ) => Array<[number, number | null]>;
}

interface RawPauseInterval {
    start: number;
    end: number;
    source: 'event' | 'gap';
}

/** Minimum duration (seconds) for an explicit FIT pause/resume pair to render as a visual gap/marker. */
const VISUAL_PAUSE_MIN_SECONDS = 10;

/** Fallback gap thresholds mirroring ActivityDerivedMetricsService & streamSelection. */
const FALLBACK_PAUSE_MIN_SECONDS = 15;
const FALLBACK_PAUSE_MEDIAN_MULTIPLIER = 4;

/** Adjacent pause/resume events separated by <= 2s are coalesced into a single pause. */
const MERGE_ADJACENT_PAUSE_GAP_SECONDS = 2;

const NICE_TIME_STEPS_SECONDS = [
    15, 30, 60, 120, 180, 300, 600, 900, 1200, 1800, 3600, 7200, 10800, 14400,
];

export function resolveNiceTimeInterval(spanSeconds: number): number {
    if (!Number.isFinite(spanSeconds) || spanSeconds <= 0) {
        return 60;
    }

    for (const step of NICE_TIME_STEPS_SECONDS) {
        if (spanSeconds / step <= 7.5) {
            return step;
        }
    }

    return Math.ceil(spanSeconds / 6 / 3600) * 3600;
}

/**
 * Extract the scalar Y value from an ECharts tooltip parameter value (supports `[x, y]`,
 * `{ value: [x, y] }`, or bare numbers).
 */
export function extractEChartsYValue(raw: unknown): number | null {
    if (typeof raw === 'number') {
        return Number.isFinite(raw) ? raw : null;
    }

    if (Array.isArray(raw)) {
        const y = raw[1];

        return typeof y === 'number' && Number.isFinite(y) ? y : null;
    }

    if (raw !== null && typeof raw === 'object' && 'value' in raw) {
        return extractEChartsYValue((raw as { value: unknown }).value);
    }

    return null;
}

/**
 * Extract the scalar X value from an ECharts tooltip parameter item.
 */
export function extractEChartsXValue(item: {
    axisValue?: unknown;
    value?: unknown;
}): number | null {
    if (typeof item.axisValue === 'number' && Number.isFinite(item.axisValue)) {
        return item.axisValue;
    }

    if (Array.isArray(item.value)) {
        const x = item.value[0];

        return typeof x === 'number' && Number.isFinite(x) ? x : null;
    }

    return null;
}

function medianPositiveStep(series: StreamPoint[]): number {
    const deltas: number[] = [];

    for (let i = 1; i < series.length; i += 1) {
        const dt = series[i].time - series[i - 1].time;

        if (Number.isFinite(dt) && dt > 0) {
            deltas.push(dt);
        }
    }

    if (deltas.length === 0) {
        return 1;
    }

    deltas.sort((a, b) => a - b);

    return deltas[Math.floor(deltas.length / 2)];
}

function extractRawPauseIntervals(
    series: StreamPoint[],
    events: ActivityEventItem[] = [],
): RawPauseInterval[] {
    if (series.length < 2) {
        return [];
    }

    const firstTime = series[0].time;
    const lastTime = series[series.length - 1].time;

    const timerEvents = events
        .filter(
            (ev) =>
                (ev.type === 'pause' || ev.type === 'resume') &&
                typeof ev.time === 'number' &&
                Number.isFinite(ev.time),
        )
        .sort((a, b) => a.time - b.time);

    if (timerEvents.length > 0) {
        const paired: RawPauseInterval[] = [];
        let openPauseStart: number | null = null;

        for (const ev of timerEvents) {
            if (ev.type === 'pause') {
                if (openPauseStart === null) {
                    openPauseStart = ev.time;
                }
            } else if (ev.type === 'resume' && openPauseStart !== null) {
                const start = Math.max(firstTime, openPauseStart);
                const end = Math.min(lastTime, ev.time);

                if (end > start) {
                    paired.push({ start, end, source: 'event' });
                }

                openPauseStart = null;
            }
        }

        const merged: RawPauseInterval[] = [];

        for (const interval of paired) {
            const prev = merged[merged.length - 1];

            if (
                prev &&
                interval.start - prev.end <= MERGE_ADJACENT_PAUSE_GAP_SECONDS
            ) {
                prev.end = Math.max(prev.end, interval.end);
            } else {
                merged.push({ ...interval });
            }
        }

        return merged;
    }

    // Fallback: infer pause gaps from sampling timestamp jumps (non-FIT / legacy streams)
    const medianStep = medianPositiveStep(series);
    const threshold = Math.max(
        FALLBACK_PAUSE_MIN_SECONDS,
        medianStep * FALLBACK_PAUSE_MEDIAN_MULTIPLIER,
    );
    const inferred: RawPauseInterval[] = [];

    for (let i = 1; i < series.length; i += 1) {
        const prevTime = series[i - 1].time;
        const currTime = series[i].time;
        const dt = currTime - prevTime;

        if (Number.isFinite(dt) && dt > threshold) {
            inferred.push({ start: prevTime, end: currTime, source: 'gap' });
        }
    }

    return inferred;
}

function computeRecordedTimeForElapsed(
    elapsed: number,
    firstTime: number,
    rawPauses: RawPauseInterval[],
): number {
    let pausedBefore = 0;

    for (const pause of rawPauses) {
        if (elapsed <= pause.start) {
            break;
        }

        if (elapsed >= pause.end) {
            pausedBefore += pause.end - pause.start;
        } else {
            pausedBefore += elapsed - pause.start;
            break;
        }
    }

    return Math.max(0, elapsed - firstTime - pausedBefore);
}

/**
 * Compute per-sample recorded times and detected visual pause gaps for a stream.
 */
export function analyzeStreamPauses(
    series: StreamPoint[],
    events: ActivityEventItem[] = [],
): StreamPauseAnalysis {
    if (series.length === 0) {
        return {
            recordedTimes: [],
            pauses: [],
            totalPausedSeconds: 0,
            pauseBreakAfterIndices: new Set(),
            rawPauses: [],
        };
    }

    const firstTime = series[0].time;
    const rawPauses = extractRawPauseIntervals(series, events);
    const totalPausedSeconds = rawPauses.reduce(
        (sum, p) => sum + (p.end - p.start),
        0,
    );

    const recordedTimes: number[] = [];

    for (let i = 0; i < series.length; i += 1) {
        const rec = computeRecordedTimeForElapsed(
            series[i].time,
            firstTime,
            rawPauses,
        );
        const prev = i > 0 ? recordedTimes[i - 1] : 0;
        recordedTimes.push(Math.max(prev, Number(rec.toFixed(2))));
    }

    const pauses: StreamPauseGap[] = [];
    const pauseBreakAfterIndices = new Set<number>();

    for (const raw of rawPauses) {
        const durationSeconds = raw.end - raw.start;

        if (
            raw.source === 'event' &&
            durationSeconds < VISUAL_PAUSE_MIN_SECONDS
        ) {
            continue;
        }

        // Find last sample at or before pause start (with 1s tolerance for downsampling rounding)
        let beforeIndex = -1;

        for (let i = 0; i < series.length; i += 1) {
            if (series[i].time <= raw.start + 1) {
                beforeIndex = i;
            } else {
                break;
            }
        }

        if (beforeIndex < 0 || beforeIndex >= series.length - 1) {
            continue;
        }

        let afterIndex = -1;

        for (let i = beforeIndex + 1; i < series.length; i += 1) {
            if (series[i].time >= raw.end - 1) {
                afterIndex = i;
                break;
            }
        }

        if (afterIndex === -1 || afterIndex <= beforeIndex) {
            continue;
        }

        // Coalesce if a prior pause already resolved to the exact same sample gap
        const prevGap = pauses[pauses.length - 1];

        if (prevGap && prevGap.beforeIndex === beforeIndex) {
            prevGap.afterIndex = Math.max(prevGap.afterIndex, afterIndex);
            prevGap.endElapsed = Math.min(
                series[prevGap.afterIndex].time,
                Math.max(prevGap.endElapsed, raw.end),
            );
            prevGap.durationSeconds = Math.round(
                prevGap.endElapsed - prevGap.startElapsed,
            );
            continue;
        }

        const startElapsed = Math.max(series[beforeIndex].time, raw.start);
        const endElapsed = Math.min(series[afterIndex].time, raw.end);

        const d1 = series[beforeIndex].distance;
        const d2 = series[afterIndex].distance;
        const distanceMeters =
            typeof d1 === 'number' && Number.isFinite(d1)
                ? d1
                : typeof d2 === 'number' && Number.isFinite(d2)
                  ? d2
                  : null;

        pauses.push({
            beforeIndex,
            afterIndex,
            startElapsed,
            endElapsed: Math.max(startElapsed, endElapsed),
            durationSeconds: Math.round(durationSeconds),
            recordedTime: recordedTimes[beforeIndex],
            distanceMeters,
            source: raw.source,
        });
        pauseBreakAfterIndices.add(beforeIndex);
    }

    return {
        recordedTimes,
        pauses,
        totalPausedSeconds: Math.round(totalPausedSeconds),
        pauseBreakAfterIndices,
        rawPauses,
    };
}

function buildMonotonicDistances(
    series: StreamPoint[],
    distanceFromMeters: (meters: number) => number,
): number[] {
    const out: number[] = [];
    let lastValid = 0;

    for (let i = 0; i < series.length; i += 1) {
        const raw = series[i].distance;

        if (typeof raw === 'number' && Number.isFinite(raw)) {
            const converted = distanceFromMeters(raw);
            lastValid = Math.max(lastValid, converted);
        }

        out.push(Number(lastValid.toFixed(4)));
    }

    return out;
}

function lowerBound(arr: number[], target: number): number {
    let lo = 0;
    let hi = arr.length;

    while (lo < hi) {
        const mid = (lo + hi) >> 1;

        if (arr[mid] < target) {
            lo = mid + 1;
        } else {
            hi = mid;
        }
    }

    return lo;
}

export function buildStreamAxisProjection(params: {
    series: StreamPoint[];
    events?: ActivityEventItem[];
    pauseAnalysis?: StreamPauseAnalysis;
    mode: StreamXAxisMode;
    distanceUnit: string;
    distanceFromMeters: (meters: number) => number;
}): StreamAxisProjection {
    const {
        series,
        events = [],
        pauseAnalysis,
        mode,
        distanceUnit,
        distanceFromMeters,
    } = params;

    const {
        recordedTimes,
        pauses,
        totalPausedSeconds,
        pauseBreakAfterIndices,
        rawPauses,
    } = pauseAnalysis ?? analyzeStreamPauses(series, events);
    const elapsedTimes = series.map((p) => p.time);

    const hasDistance = series.some(
        (p) =>
            p.distance !== null &&
            Number.isFinite(p.distance) &&
            p.distance > 0,
    );
    const effectiveMode: StreamXAxisMode =
        mode === 'distance' && !hasDistance ? 'recorded' : mode;

    let xValues: number[];

    if (effectiveMode === 'distance') {
        xValues = buildMonotonicDistances(series, distanceFromMeters);
    } else if (effectiveMode === 'recorded') {
        xValues = recordedTimes;
    } else {
        xValues = elapsedTimes;
    }

    const min = xValues.length > 0 ? xValues[0] : 0;
    const max = xValues.length > 0 ? xValues[xValues.length - 1] : 0;
    const span = Math.max(0, max - min);
    const tickInterval =
        effectiveMode === 'distance'
            ? undefined
            : resolveNiceTimeInterval(span);

    const firstTime = elapsedTimes[0] ?? 0;
    const lastTime = elapsedTimes[elapsedTimes.length - 1] ?? 0;

    function pausePosition(pause: StreamPauseGap): {
        x: number;
        startX: number;
        endX: number;
    } {
        if (effectiveMode === 'elapsed') {
            const startX = pause.startElapsed;
            const endX = pause.endElapsed;

            return {
                x: (startX + endX) / 2,
                startX,
                endX,
            };
        }

        if (effectiveMode === 'recorded') {
            const x = pause.recordedTime;

            return { x, startX: x, endX: x };
        }

        const x =
            pause.distanceMeters !== null
                ? Number(distanceFromMeters(pause.distanceMeters).toFixed(4))
                : (xValues[pause.beforeIndex] ?? 0);

        return { x, startX: x, endX: x };
    }

    function findPauseAtX(x: number): StreamPauseGap | null {
        if (effectiveMode !== 'elapsed' || !Number.isFinite(x)) {
            return null;
        }

        for (const pause of pauses) {
            if (x > pause.startElapsed && x < pause.endElapsed) {
                return pause;
            }
        }

        return null;
    }

    function xForIndex(index: number): number {
        if (xValues.length === 0) {
            return 0;
        }

        const clamped = Math.max(
            0,
            Math.min(xValues.length - 1, Math.floor(index)),
        );

        return xValues[clamped];
    }

    function xForElapsedTime(
        elapsedSeconds: number,
        maxOvershootSeconds?: number,
    ): number | null {
        if (series.length === 0 || !Number.isFinite(elapsedSeconds)) {
            return null;
        }

        if (maxOvershootSeconds !== undefined) {
            if (
                elapsedSeconds < firstTime - maxOvershootSeconds ||
                elapsedSeconds > lastTime + maxOvershootSeconds
            ) {
                return null;
            }
        }

        const clampedElapsed = Math.max(
            firstTime,
            Math.min(lastTime, elapsedSeconds),
        );

        if (effectiveMode === 'elapsed') {
            return clampedElapsed;
        }

        if (effectiveMode === 'recorded') {
            return Number(
                computeRecordedTimeForElapsed(
                    clampedElapsed,
                    firstTime,
                    rawPauses,
                ).toFixed(2),
            );
        }

        // Distance mode: interpolate between bracketing elapsed timestamps
        const hi = lowerBound(elapsedTimes, clampedElapsed);

        if (hi <= 0) {
            return xValues[0];
        }

        if (hi >= elapsedTimes.length) {
            return xValues[xValues.length - 1];
        }

        const lo = hi - 1;
        const tLo = elapsedTimes[lo];
        const tHi = elapsedTimes[hi];

        if (tHi <= tLo) {
            return xValues[hi];
        }

        // If the timestamp sits inside a pause gap, anchor at the pre-pause distance
        if (pauseBreakAfterIndices.has(lo)) {
            return xValues[lo];
        }

        const ratio = (clampedElapsed - tLo) / (tHi - tLo);

        return Number(
            (xValues[lo] + ratio * (xValues[hi] - xValues[lo])).toFixed(4),
        );
    }

    function resolveIndexForX(
        x: number,
        snapOutsidePause = false,
    ): number | null {
        if (xValues.length === 0 || !Number.isFinite(x)) {
            return null;
        }

        if (!snapOutsidePause && findPauseAtX(x) !== null) {
            return null;
        }

        const hi = lowerBound(xValues, x);

        if (hi <= 0) {
            return 0;
        }

        if (hi >= xValues.length) {
            return xValues.length - 1;
        }

        const lo = hi - 1;

        return Math.abs(x - xValues[lo]) <= Math.abs(xValues[hi] - x) ? lo : hi;
    }

    function formatAxisTick(x: number): string {
        if (!Number.isFinite(x)) {
            return '';
        }

        if (effectiveMode === 'distance') {
            const decimals = span < 2 ? 2 : span < 15 ? 1 : 0;

            return `${x.toFixed(decimals)} ${distanceUnit}`;
        }

        return formatDurationClock(Math.max(0, Math.round(x)));
    }

    function formatTooltipHeader(
        x: number,
        sampleIndex: number | null,
    ): string {
        const activePause = findPauseAtX(x);

        if (activePause) {
            const label = activePause.source === 'gap' ? 'Gap' : 'Paused';

            return `${label} · ${formatDurationClock(activePause.durationSeconds)} (${formatDurationClock(activePause.startElapsed)} – ${formatDurationClock(activePause.endElapsed)})`;
        }

        if (sampleIndex !== null && series[sampleIndex]) {
            const pt = series[sampleIndex];
            const distText =
                hasDistance && pt.distance !== null
                    ? `${distanceFromMeters(pt.distance).toFixed(2)} ${distanceUnit}`
                    : null;
            const recText = formatDurationClock(recordedTimes[sampleIndex]);
            const elapText = formatDurationClock(pt.time);
            const hasDiff = Math.abs(pt.time - recordedTimes[sampleIndex]) >= 2;

            if (effectiveMode === 'distance') {
                const timePart = hasDiff
                    ? `${recText} rec · ${elapText} elap`
                    : recText;

                return distText ? `${distText} · ${timePart}` : timePart;
            }

            if (effectiveMode === 'recorded') {
                const parts = [recText];

                if (hasDiff) {
                    parts.push(`elap ${elapText}`);
                }

                if (distText) {
                    parts.push(distText);
                }

                return parts.join(' · ');
            }

            // Elapsed mode
            const parts = [elapText];

            if (hasDiff) {
                parts.push(`rec ${recText}`);
            }

            if (distText) {
                parts.push(distText);
            }

            return parts.join(' · ');
        }

        return formatAxisTick(x);
    }

    function toLineData(
        values: Array<number | null>,
        options?: {
            breakAtPauses?: boolean;
            keepInternalNulls?: boolean;
        },
    ): Array<[number, number | null]> {
        const breakAtPauses =
            options?.breakAtPauses ?? effectiveMode === 'elapsed';
        const keepInternalNulls = options?.keepInternalNulls ?? false;
        const pausesByBeforeIndex = new Map<number, StreamPauseGap>();

        if (breakAtPauses && pauses.length > 0) {
            for (const pause of pauses) {
                pausesByBeforeIndex.set(pause.beforeIndex, pause);
            }
        }

        const out: Array<[number, number | null]> = [];

        for (let i = 0; i < series.length; i += 1) {
            const val = i < values.length ? values[i] : null;
            const x = xValues[i];

            if (val !== null && Number.isFinite(val)) {
                out.push([x, val]);
            } else if (keepInternalNulls) {
                out.push([x, null]);
            }

            const pause = pausesByBeforeIndex.get(i);

            if (pause && effectiveMode === 'elapsed') {
                const gapSpan = pause.endElapsed - pause.startElapsed;

                if (gapSpan > 0) {
                    // Place null anchor points across the gap so ECharts breaks the line AND
                    // hovering anywhere inside a wide pause snaps cleanly to the pause state.
                    const anchorCount = Math.max(
                        1,
                        Math.min(12, Math.floor(gapSpan / 30) + 1),
                    );

                    for (let k = 1; k <= anchorCount; k += 1) {
                        const frac = k / (anchorCount + 1);
                        const nullX = Number(
                            (pause.startElapsed + gapSpan * frac).toFixed(2),
                        );
                        out.push([nullX, null]);
                    }
                }
            }
        }

        return out;
    }

    return {
        mode: effectiveMode,
        hasDistance,
        xValues,
        recordedTimes,
        elapsedTimes,
        min,
        max,
        tickInterval,
        pauses,
        totalPausedSeconds,
        pauseBreakAfterIndices,
        xForElapsedTime,
        xForIndex,
        resolveIndexForX,
        findPauseAtX,
        pausePosition,
        formatAxisTick,
        formatTooltipHeader,
        toLineData,
    };
}
