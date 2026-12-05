<script setup lang="ts">
import type {
    ECharts,
    EChartsOption,
    TooltipComponentPositionCallback,
} from 'echarts';
import * as echarts from 'echarts';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useChartTheme } from '@/composables/useChartTheme';
import {
    acquireGroupDirectionTracker,
    computeDirectionalTooltipPosition,
    createHorizontalDirectionTracker,
    releaseGroupDirectionTracker,
    type HorizontalDirectionTracker,
} from '@/lib/chartTooltipDirection';

type AxisPointerEvent = {
    axesInfo?: Array<{
        value?: number;
    }>;
};

export type ChartPointClickPayload = {
    dataIndex: number;
    name: string;
    seriesName?: string;
    xValue?: number;
};

const props = withDefaults(
    defineProps<{
        option: EChartsOption;
        /** Partial option merged on top of `option` (e.g. highlights) without a full re-render. */
        overlayOption?: EChartsOption | null;
        height?: number | string;
        group?: string;
        ariaLabel?: string;
    }>(),
    {
        overlayOption: null,
        height: 240,
        group: undefined,
        ariaLabel: undefined,
    },
);

const emit = defineEmits<{
    hoverAxisValue: [value: number | null];
    pointClick: [payload: ChartPointClickPayload];
}>();

const containerRef = ref<HTMLElement | null>(null);
let chart: ECharts | null = null;
let resizeObserver: ResizeObserver | null = null;

const localDirectionTracker = createHorizontalDirectionTracker();
let acquiredGroup: string | null = null;
let activeDirectionTracker: HorizontalDirectionTracker = localDirectionTracker;

function syncDirectionTracker(group: string | undefined): void {
    const nextGroup = group ?? null;

    if (acquiredGroup === nextGroup) {
        return;
    }

    if (acquiredGroup !== null) {
        releaseGroupDirectionTracker(acquiredGroup);
    }

    acquiredGroup = nextGroup;
    activeDirectionTracker =
        nextGroup !== null
            ? acquireGroupDirectionTracker(nextGroup)
            : localDirectionTracker;
}

function handlePointerDown(event: PointerEvent): void {
    activeDirectionTracker.resetAnchor(event.clientX);
}

function handlePointerMove(event: PointerEvent): void {
    activeDirectionTracker.update(event.clientX);
}

function handlePointerLeave(event: PointerEvent): void {
    if (event.pointerType === 'mouse') {
        activeDirectionTracker.resetAnchor();
    }
}

function handleTouchStart(event: TouchEvent): void {
    const touch = event.touches[0];

    if (touch) {
        activeDirectionTracker.resetAnchor(touch.clientX);
    }
}

function handleTouchMove(event: TouchEvent): void {
    const touch = event.touches[0];

    if (touch) {
        activeDirectionTracker.update(touch.clientX);
    }
}

const resolveDirectionalTooltipPosition: TooltipComponentPositionCallback = (
    point,
    _params,
    _el,
    _rect,
    size,
) =>
    computeDirectionalTooltipPosition({
        point,
        contentSize: size.contentSize,
        viewSize: size.viewSize,
        direction: activeDirectionTracker.getDirection(),
    });

const {
    textColor,
    tooltipBg,
    tooltipBorder,
    tooltipText,
    tooltipExtraCssText,
    fontFamilyMono,
} = useChartTheme();

const containerStyle = computed(() => ({
    height:
        typeof props.height === 'number' ? `${props.height}px` : props.height,
}));

const mergedOption = computed<EChartsOption>(() => {
    const opt = props.option;
    const baseTooltip = {
        confine: true,
        transitionDuration: 0.18,
        position: resolveDirectionalTooltipPosition,
        backgroundColor: tooltipBg.value,
        borderColor: tooltipBorder.value,
        borderWidth: 1,
        extraCssText: tooltipExtraCssText.value,
        textStyle: {
            color: tooltipText.value,
            fontFamily: fontFamilyMono,
            fontSize: 12,
        },
    };

    let tooltip = opt.tooltip;

    if (tooltip && !Array.isArray(tooltip)) {
        tooltip = {
            ...baseTooltip,
            ...tooltip,
            extraCssText: [baseTooltip.extraCssText, tooltip.extraCssText]
                .filter(Boolean)
                .join(' '),
            textStyle: {
                ...baseTooltip.textStyle,
                ...tooltip.textStyle,
            },
        };
    }

    return {
        backgroundColor: 'transparent',
        textStyle: {
            color: textColor.value,
            fontFamily: fontFamilyMono,
        },
        ...opt,
        ...(tooltip !== undefined ? { tooltip } : {}),
    };
});

function renderChart(): void {
    if (!chart) {
        return;
    }

    chart.setOption(mergedOption.value, { notMerge: true });

    if (props.overlayOption) {
        chart.setOption(props.overlayOption);
    }
}

onMounted(() => {
    const container = containerRef.value;

    if (!container) {
        return;
    }

    syncDirectionTracker(props.group);

    container.addEventListener('pointerdown', handlePointerDown, {
        capture: true,
        passive: true,
    });
    container.addEventListener('pointermove', handlePointerMove, {
        capture: true,
        passive: true,
    });
    container.addEventListener('pointerleave', handlePointerLeave, {
        capture: true,
        passive: true,
    });
    container.addEventListener('touchstart', handleTouchStart, {
        capture: true,
        passive: true,
    });
    container.addEventListener('touchmove', handleTouchMove, {
        capture: true,
        passive: true,
    });

    chart = echarts.init(container, undefined, {
        renderer: 'canvas',
    });

    if (props.group) {
        chart.group = props.group;
        echarts.connect(props.group);
    }

    chart.on('updateAxisPointer', (event: unknown) => {
        const axesInfo = (event as AxisPointerEvent)?.axesInfo;
        const firstValue = axesInfo?.[0]?.value;

        if (typeof firstValue === 'number' && Number.isFinite(firstValue)) {
            emit('hoverAxisValue', firstValue);
        }
    });

    chart.on('globalout', () => {
        emit('hoverAxisValue', null);
    });

    chart.on('click', (params) => {
        if (typeof params.dataIndex === 'number') {
            let xValue: number | undefined;

            if (
                Array.isArray(params.value) &&
                typeof params.value[0] === 'number' &&
                Number.isFinite(params.value[0])
            ) {
                xValue = params.value[0];
            } else if (
                params.data !== null &&
                typeof params.data === 'object' &&
                'value' in params.data &&
                Array.isArray((params.data as { value?: unknown }).value)
            ) {
                const candidate = (params.data as { value: unknown[] })
                    .value[0];

                if (
                    typeof candidate === 'number' &&
                    Number.isFinite(candidate)
                ) {
                    xValue = candidate;
                }
            }

            emit('pointClick', {
                dataIndex: params.dataIndex,
                name: typeof params.name === 'string' ? params.name : '',
                seriesName:
                    typeof params.seriesName === 'string'
                        ? params.seriesName
                        : undefined,
                xValue,
            });
        }
    });

    renderChart();

    if (typeof ResizeObserver !== 'undefined') {
        resizeObserver = new ResizeObserver(() => {
            chart?.resize();
        });
        resizeObserver.observe(container);
    }
});

watch(mergedOption, () => {
    renderChart();
});

watch(
    () => props.overlayOption,
    (overlay, previous) => {
        if (!chart) {
            return;
        }

        if (overlay) {
            chart.setOption(overlay, { lazyUpdate: true });
        } else if (previous) {
            renderChart();
        }
    },
);

watch(
    () => props.group,
    (group) => {
        syncDirectionTracker(group);

        if (!chart) {
            return;
        }

        chart.group = group ?? '';

        if (group) {
            echarts.connect(group);
        }
    },
);

onBeforeUnmount(() => {
    const container = containerRef.value;

    if (container) {
        container.removeEventListener('pointerdown', handlePointerDown, {
            capture: true,
        });
        container.removeEventListener('pointermove', handlePointerMove, {
            capture: true,
        });
        container.removeEventListener('pointerleave', handlePointerLeave, {
            capture: true,
        });
        container.removeEventListener('touchstart', handleTouchStart, {
            capture: true,
        });
        container.removeEventListener('touchmove', handleTouchMove, {
            capture: true,
        });
    }

    syncDirectionTracker(undefined);
    resizeObserver?.disconnect();
    resizeObserver = null;
    chart?.dispose();
    chart = null;
});
</script>

<template>
    <div
        ref="containerRef"
        class="w-full min-w-0"
        :style="containerStyle"
        :role="ariaLabel ? 'img' : undefined"
        :aria-label="ariaLabel"
    />
</template>
