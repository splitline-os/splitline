import type { DateWindowMeta } from '@/components/DateRangeControl.vue';

export interface DateWindowQueryKeys {
    range: string;
    end: string;
    from: string;
    to: string;
}

export interface DateWindowQueryState {
    range: string;
    end?: string | null;
    from?: string | null;
    to?: string | null;
    isLatest?: boolean;
}

export interface BuildDateWindowQueryOptions {
    prefix?: string;
    rangeKey?: string;
    defaultRange?: string;
    alwaysIncludeRange?: boolean;
}

export interface DateWindowNextState {
    range: string;
    end: string | null;
    from: string | null;
    to: string | null;
}

export interface UseDateWindowFilterOptions extends BuildDateWindowQueryOptions {
    window: () => DateWindowMeta;
    onNavigate: (
        query: Record<string, string>,
        nextState: DateWindowNextState,
    ) => void;
}

export interface UseDateWindowFilterReturn {
    keys: DateWindowQueryKeys;
    buildQuery: (state: DateWindowQueryState) => Record<string, string>;
    selectPreset: (range: string) => void;
    step: (end: string | null) => void;
    applyCustom: (payload: { from: string | null; to: string | null }) => void;
}

export function resolveDateWindowKeys(
    options: Pick<BuildDateWindowQueryOptions, 'prefix' | 'rangeKey'> = {},
): DateWindowQueryKeys {
    if (options.prefix) {
        const p = options.prefix;

        return {
            range: options.rangeKey ?? `${p}Range`,
            end: `${p}End`,
            from: `${p}From`,
            to: `${p}To`,
        };
    }

    return {
        range: options.rangeKey ?? 'range',
        end: 'end',
        from: 'from',
        to: 'to',
    };
}

/**
 * Serialize a date window state into clean URL query parameters, omitting
 * default range values and clearing stale bounds when switching modes.
 */
export function buildDateWindowQuery(
    state: DateWindowQueryState,
    options: BuildDateWindowQueryOptions = {},
): Record<string, string> {
    const keys = resolveDateWindowKeys(options);
    const query: Record<string, string> = {};

    const shouldIncludeRange =
        Boolean(state.range) &&
        (options.alwaysIncludeRange ||
            !options.defaultRange ||
            state.range !== options.defaultRange);

    if (shouldIncludeRange) {
        query[keys.range] = state.range;
    }

    if (state.range === 'custom') {
        if (state.from) {
            query[keys.from] = state.from;
        }

        if (state.to) {
            query[keys.to] = state.to;
        }
    } else if (state.range !== 'all' && !state.isLatest && state.end) {
        query[keys.end] = state.end;
    }

    return query;
}

/**
 * Wire DateRangeControl's selectPreset / step / applyCustom events to query-param navigation.
 */
export function useDateWindowFilter(
    options: UseDateWindowFilterOptions,
): UseDateWindowFilterReturn {
    const keys = resolveDateWindowKeys(options);

    function buildQuery(state: DateWindowQueryState): Record<string, string> {
        return buildDateWindowQuery(state, options);
    }

    function dispatch(nextState: DateWindowNextState): void {
        options.onNavigate(buildQuery(nextState), nextState);
    }

    function selectPreset(range: string): void {
        dispatch({
            range,
            end: null,
            from: null,
            to: null,
        });
    }

    function step(end: string | null): void {
        dispatch({
            range: options.window().range,
            end,
            from: null,
            to: null,
        });
    }

    function applyCustom(payload: {
        from: string | null;
        to: string | null;
    }): void {
        dispatch({
            range: 'custom',
            end: null,
            from: payload.from,
            to: payload.to,
        });
    }

    return {
        keys,
        buildQuery,
        selectPreset,
        step,
        applyCustom,
    };
}
