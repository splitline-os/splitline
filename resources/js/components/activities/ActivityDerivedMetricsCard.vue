<script setup lang="ts">
import {
    Gauge,
    HeartPulse,
    Minus,
    TrendingDown,
    TrendingUp,
} from '@lucide/vue';
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import {
    buildHrIntensityBarSegments,
    formatDecouplingPct,
    formatSplitDirection,
    getDecouplingBadge,
    getDerivedMetricMeta,
    getHrIntensitySegments,
    getPacingBadge,
    hasAnyDerivedMetrics,
    hasDerivedDecoupling,
    hasDerivedEfficiencyFactor,
    hasDerivedHrSplit,
    hasDerivedPacing,
} from '@/lib/derivedMetrics';
import { formatNumber } from '@/lib/format';
import { useUnits } from '@/lib/units';
import type { ActivityDerivedMetricsPayload } from '@/types/activity';

const props = defineProps<{
    derivedMetrics: ActivityDerivedMetricsPayload | null;
}>();

const { efficiencyFactorFromMetric, efficiencyFactorUnit } = useUnits();

const hasDecoupling = computed<boolean>(() =>
    hasDerivedDecoupling(props.derivedMetrics),
);

const hasEf = computed<boolean>(() =>
    hasDerivedEfficiencyFactor(props.derivedMetrics),
);

const hasPacing = computed<boolean>(() =>
    hasDerivedPacing(props.derivedMetrics),
);

const hasHrSplit = computed<boolean>(() =>
    hasDerivedHrSplit(props.derivedMetrics),
);

const isVisible = computed<boolean>(() =>
    hasAnyDerivedMetrics(props.derivedMetrics),
);

const visibleTileCount = computed<number>(
    () =>
        Number(hasDecoupling.value) +
        Number(hasEf.value) +
        Number(hasPacing.value) +
        Number(hasHrSplit.value),
);

const gridColsClass = computed<string>(() => {
    if (visibleTileCount.value <= 1) {
        return 'grid-cols-1';
    }

    if (visibleTileCount.value === 2) {
        return 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-2';
    }

    if (visibleTileCount.value === 3) {
        return 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-3';
    }

    return 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-4';
});

const metricMeta = computed(() =>
    getDerivedMetricMeta(
        props.derivedMetrics?.decoupling_metric,
        efficiencyFactorUnit,
    ),
);

function convertEfValue(value: number | null | undefined): number | null {
    return efficiencyFactorFromMetric(
        value,
        props.derivedMetrics?.decoupling_metric,
    );
}

const decouplingBadge = computed(() =>
    getDecouplingBadge(props.derivedMetrics),
);

const formattedDecoupling = computed<string>(() =>
    formatDecouplingPct(props.derivedMetrics?.decoupling_pct),
);

const pacingBadge = computed(() =>
    getPacingBadge(props.derivedMetrics?.pacing_strategy),
);

const splitDirectionText = computed<string | null>(() =>
    formatSplitDirection(props.derivedMetrics?.split_ratio),
);

const hrBarSegments = computed<StackedBarSegment[]>(() =>
    buildHrIntensityBarSegments(getHrIntensitySegments(props.derivedMetrics)),
);
</script>

<template>
    <section
        v-if="isVisible && derivedMetrics"
        class="rounded-xl border border-zinc-200/90 bg-white p-4 sm:p-5 dark:border-zinc-800/90 dark:bg-[#141417]"
    >
        <!-- Header (aligned with sibling telemetry cards) -->
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="size-1.5 rounded-full bg-emerald-500" />
                <h2
                    class="font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Aerobic Efficiency &amp; Pacing
                </h2>
            </div>

            <span
                v-if="hasDecoupling"
                class="font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
            >
                {{ metricMeta.subtitle }}
            </span>
        </div>

        <!-- Core Metrics Grid -->
        <div class="grid gap-3" :class="gridColsClass">
            <!-- 1. Aerobic Decoupling -->
            <div
                v-if="hasDecoupling"
                class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>Aerobic Decoupling</span>
                        <InfoPopover topic="decoupling">
                            <div
                                class="rounded-md border border-zinc-200/70 bg-zinc-50 px-2 py-1 font-mono text-[10.5px] text-zinc-700 dark:border-zinc-800 dark:bg-zinc-900/80 dark:text-zinc-300"
                            >
                                This session uses
                                <strong
                                    class="text-zinc-900 dark:text-zinc-100"
                                >
                                    {{ metricMeta.code }}
                                </strong>
                                · {{ metricMeta.basisDescription }}
                            </div>
                        </InfoPopover>
                    </span>
                    <span
                        class="rounded bg-zinc-200/70 px-1.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300"
                    >
                        {{ metricMeta.code }}
                    </span>
                </div>
                <div class="mt-1.5 flex flex-wrap items-baseline gap-2">
                    <span
                        class="font-mono text-xl font-semibold tracking-tight tabular-nums"
                        :class="
                            decouplingBadge?.valueClass ??
                            'text-zinc-900 dark:text-zinc-100'
                        "
                    >
                        {{ formattedDecoupling }}
                    </span>
                    <span
                        v-if="decouplingBadge"
                        class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 font-mono text-[10px] font-medium"
                        :class="decouplingBadge.badgeClass"
                    >
                        <span
                            class="size-1.5 rounded-full"
                            :class="decouplingBadge.dotClass"
                        />
                        <span>{{ decouplingBadge.label }}</span>
                    </span>
                </div>
                <div
                    v-if="
                        derivedMetrics.first_half_ef !== null &&
                        derivedMetrics.second_half_ef !== null
                    "
                    class="mt-1 font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    1st
                    {{
                        formatNumber(
                            convertEfValue(derivedMetrics.first_half_ef),
                            2,
                        )
                    }}
                    → 2nd
                    {{
                        formatNumber(
                            convertEfValue(derivedMetrics.second_half_ef),
                            2,
                        )
                    }}
                    EF
                </div>
            </div>

            <!-- 2. Efficiency Factor -->
            <div
                v-if="hasEf"
                class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>Efficiency Factor</span>
                        <InfoPopover topic="efficiency_factor" />
                    </span>
                    <Gauge class="size-3.5 text-zinc-400 dark:text-zinc-500" />
                </div>
                <div class="mt-1.5 flex items-baseline gap-1.5 tabular-nums">
                    <span
                        class="font-mono text-xl font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                    >
                        {{
                            formatNumber(
                                convertEfValue(
                                    derivedMetrics.efficiency_factor,
                                ),
                                2,
                            )
                        }}
                    </span>
                    <span
                        class="font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                    >
                        {{ metricMeta.efUnit }}
                    </span>
                </div>
                <div
                    class="mt-1 font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                >
                    Higher EF = more output per heartbeat
                </div>
            </div>

            <!-- 3. Pacing Strategy & Consistency -->
            <div
                v-if="hasPacing"
                class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>Split Pacing</span>
                        <InfoPopover topic="pacing_strategy" />
                    </span>
                    <span
                        v-if="pacingBadge"
                        class="inline-flex items-center gap-1 font-mono text-[10px] font-medium"
                        :class="pacingBadge.toneClass"
                    >
                        <TrendingUp
                            v-if="pacingBadge.icon === 'up'"
                            class="size-3"
                        />
                        <TrendingDown
                            v-else-if="pacingBadge.icon === 'down'"
                            class="size-3"
                        />
                        <Minus v-else class="size-3" />
                        <span>{{ pacingBadge.label }}</span>
                    </span>
                </div>
                <div
                    class="mt-1.5 flex flex-wrap items-baseline gap-x-2 tabular-nums"
                >
                    <span
                        class="font-mono text-xl font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                    >
                        {{
                            derivedMetrics.split_ratio !== null
                                ? `${formatNumber(derivedMetrics.split_ratio, 3)}×`
                                : '—'
                        }}
                    </span>
                    <span
                        v-if="splitDirectionText"
                        class="font-mono text-[11px] font-medium"
                        :class="
                            pacingBadge?.toneClass ??
                            'text-zinc-500 dark:text-zinc-400'
                        "
                    >
                        {{ splitDirectionText }}
                    </span>
                </div>
                <div
                    v-if="derivedMetrics.pace_cv_pct !== null"
                    class="mt-1 flex items-center gap-1 font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    <span>
                        {{ formatNumber(derivedMetrics.pace_cv_pct, 1) }}% CV ·
                        Split pace variability
                    </span>
                    <InfoPopover topic="pace_cv" />
                </div>
            </div>

            <!-- 4. HR Intensity Split -->
            <div
                v-if="hasHrSplit"
                class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="inline-flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span>HR Intensity Split</span>
                        <InfoPopover topic="hr_intensity_split" />
                    </span>
                    <HeartPulse
                        class="size-3.5 text-rose-500/80 dark:text-rose-400/80"
                    />
                </div>

                <StackedBar
                    :segments="hrBarSegments"
                    :show-dots="false"
                    legend-class="mt-2 flex items-center justify-between gap-1 font-mono text-[10px] tabular-nums"
                    class="mt-2.5"
                />
            </div>
        </div>
    </section>
</template>
