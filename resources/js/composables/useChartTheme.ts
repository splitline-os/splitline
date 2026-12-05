import type { ComputedRef } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useAppearance } from '@/composables/useAppearance';

export const CHART_FONT_FAMILY_MONO =
    "'IBM Plex Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace";

export interface ChartAxisLabelStyle {
    color: string;
    fontFamily: string;
    fontSize: number;
    [key: string]: unknown;
}

export interface ChartSplitLineStyle {
    show?: boolean;
    lineStyle?: {
        color: string;
        type?: 'solid' | 'dashed' | 'dotted';
        opacity?: number;
        width?: number;
    };
}

export interface ChartBaseLegend {
    top: number;
    left: number;
    padding: [number, number, number, number];
    icon: string;
    itemWidth: number;
    itemHeight: number;
    textStyle: ChartAxisLabelStyle;
    [key: string]: unknown;
}

export function normalizeTooltipParams<T = Record<string, unknown>>(
    params: unknown,
): T[] {
    if (Array.isArray(params)) {
        return params as T[];
    }

    if (params === null || params === undefined) {
        return [];
    }

    return [params as T];
}

export type UseChartThemeReturn = {
    isDark: ComputedRef<boolean>;
    textColor: ComputedRef<string>;
    mutedColor: ComputedRef<string>;
    gridLineColor: ComputedRef<string>;
    tooltipBg: ComputedRef<string>;
    tooltipBorder: ComputedRef<string>;
    tooltipText: ComputedRef<string>;
    tooltipExtraCssText: ComputedRef<string>;
    fontFamilyMono: string;
    axisLabelStyle: (
        overrides?: Record<string, unknown>,
    ) => ChartAxisLabelStyle;
    splitLineStyle: (options?: {
        show?: boolean;
        type?: 'solid' | 'dashed' | 'dotted';
        opacity?: number;
        width?: number;
    }) => ChartSplitLineStyle;
    baseLegend: (overrides?: Record<string, unknown>) => ChartBaseLegend;
    normalizeTooltipParams: typeof normalizeTooltipParams;
};

const readDocumentDarkClass = (): boolean => {
    if (typeof document === 'undefined') {
        return false;
    }

    return document.documentElement.classList.contains('dark');
};

export function useChartTheme(): UseChartThemeReturn {
    const { resolvedAppearance } = useAppearance();
    const domDark = ref<boolean>(readDocumentDarkClass());

    let observer: MutationObserver | null = null;

    watch(resolvedAppearance, (nextAppearance) => {
        domDark.value =
            typeof document !== 'undefined'
                ? readDocumentDarkClass()
                : nextAppearance === 'dark';
    });

    onMounted(() => {
        domDark.value = readDocumentDarkClass();

        if (typeof MutationObserver === 'undefined') {
            return;
        }

        observer = new MutationObserver(() => {
            domDark.value = readDocumentDarkClass();
        });

        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['class'],
        });
    });

    onBeforeUnmount(() => {
        observer?.disconnect();
        observer = null;
    });

    const isDark = computed<boolean>(() => domDark.value);
    const textColor = computed<string>(() =>
        isDark.value ? '#e4e4e7' : '#27272a',
    );
    const mutedColor = computed<string>(() =>
        isDark.value ? '#a1a1aa' : '#71717a',
    );
    const gridLineColor = computed<string>(() =>
        isDark.value ? '#27272a' : '#e4e4e7',
    );
    const tooltipBg = computed<string>(() =>
        isDark.value ? 'rgba(24, 24, 27, 0.68)' : 'rgba(255, 255, 255, 0.68)',
    );
    const tooltipBorder = computed<string>(() =>
        isDark.value ? 'rgba(63, 63, 70, 0.65)' : 'rgba(228, 228, 231, 0.85)',
    );
    const tooltipText = computed<string>(() =>
        isDark.value ? '#f4f4f5' : '#18181b',
    );
    const tooltipExtraCssText = computed<string>(() =>
        isDark.value
            ? 'backdrop-filter: blur(3px); -webkit-backdrop-filter: blur(3px); border-radius: 8px; box-shadow: 0 4px 16px -2px rgba(0, 0, 0, 0.35);'
            : 'backdrop-filter: blur(3px); -webkit-backdrop-filter: blur(3px); border-radius: 8px; box-shadow: 0 4px 16px -2px rgba(0, 0, 0, 0.08);',
    );

    function axisLabelStyle(
        overrides: Record<string, unknown> = {},
    ): ChartAxisLabelStyle {
        return {
            color: mutedColor.value,
            fontFamily: CHART_FONT_FAMILY_MONO,
            fontSize: 11,
            ...overrides,
        };
    }

    function splitLineStyle(
        options: {
            show?: boolean;
            type?: 'solid' | 'dashed' | 'dotted';
            opacity?: number;
            width?: number;
        } = {},
    ): ChartSplitLineStyle {
        if (options.show === false) {
            return { show: false };
        }

        const { show, ...lineStyleOverrides } = options;

        return {
            ...(show !== undefined ? { show } : {}),
            lineStyle: {
                color: gridLineColor.value,
                ...lineStyleOverrides,
            },
        };
    }

    function baseLegend(
        overrides: Record<string, unknown> = {},
    ): ChartBaseLegend {
        const { textStyle, ...restOverrides } = overrides;
        const textStyleOverrides =
            textStyle &&
            typeof textStyle === 'object' &&
            !Array.isArray(textStyle)
                ? (textStyle as Record<string, unknown>)
                : undefined;

        return {
            top: 0,
            left: 0,
            padding: [0, 0, 0, 0],
            icon: 'roundRect',
            itemWidth: 10,
            itemHeight: 6,
            ...restOverrides,
            textStyle: axisLabelStyle(textStyleOverrides),
        };
    }

    return {
        isDark,
        textColor,
        mutedColor,
        gridLineColor,
        tooltipBg,
        tooltipBorder,
        tooltipText,
        tooltipExtraCssText,
        fontFamilyMono: CHART_FONT_FAMILY_MONO,
        axisLabelStyle,
        splitLineStyle,
        baseLegend,
        normalizeTooltipParams,
    };
}
