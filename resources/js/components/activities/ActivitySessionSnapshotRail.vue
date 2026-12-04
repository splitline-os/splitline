<script setup lang="ts">
import { ArrowRight, RefreshCw } from '@lucide/vue';
import { type Component, computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import StackedBar, {
    type StackedBarSegment,
} from '@/components/activities/StackedBar.vue';
import {
    buildWindImpactBarSegments,
    computeWindImpactSegments,
    formatNetEffectiveWind,
    formatWeatherSamplingMeta,
    hasWeatherWindImpact,
    resolveWeatherIcon,
    resolveWindBlowingToDeg,
    resolveWindCompass,
} from '@/lib/activityWeather';
import {
    buildHrIntensityBarSegments,
    formatDecouplingPct,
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
import type { MetricGlossaryTopic } from '@/lib/metricGlossary';
import { useUnits } from '@/lib/units';
import type {
    ActivityDerivedMetricsPayload,
    ActivityWeatherPayload,
} from '@/types/activity';

export interface SnapshotTelemetryCell {
    label: string;
    value: string;
    sub?: string | null;
    infoTopic?: MetricGlossaryTopic;
}

const props = withDefaults(
    defineProps<{
        derivedMetrics: ActivityDerivedMetricsPayload | null;
        weather: ActivityWeatherPayload | null;
        showWeather: boolean;
        syncingWeather?: boolean;
        disciplineTitle: string | null;
        disciplineCells: SnapshotTelemetryCell[];
        accentHex: string;
    }>(),
    {
        syncingWeather: false,
    },
);

const emit = defineEmits<{
    syncWeather: [];
    viewAllStats: [];
}>();

const {
    efficiencyFactorFromMetric,
    efficiencyFactorUnit,
    formatPrecip,
    formatSpeedKmh,
    formatTemp,
} = useUnits();

// --- Derived Metrics ---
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

const showDerivedCard = computed<boolean>(() =>
    hasAnyDerivedMetrics(props.derivedMetrics),
);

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

const pacingMeta = computed(() =>
    getPacingBadge(props.derivedMetrics?.pacing_strategy),
);

const hrBarSegments = computed<StackedBarSegment[]>(() =>
    buildHrIntensityBarSegments(getHrIntensitySegments(props.derivedMetrics)),
);

// --- Weather ---
const showWeatherCard = computed<boolean>(() => props.showWeather);

const weatherIconComponent = computed<Component>(() =>
    resolveWeatherIcon(props.weather?.icon),
);

const samplingMeta = computed<string>(() =>
    formatWeatherSamplingMeta(props.weather),
);

const windCompass = computed<string>(() => resolveWindCompass(props.weather));

const windBlowingToDeg = computed<number | null>(() =>
    resolveWindBlowingToDeg(props.weather?.wind_direction_deg),
);

const hasWindImpact = computed<boolean>(() =>
    hasWeatherWindImpact(props.weather),
);

const windImpactSegments = computed(() =>
    computeWindImpactSegments(props.weather),
);

const windImpactBarSegments = computed<StackedBarSegment[]>(() =>
    buildWindImpactBarSegments(windImpactSegments.value),
);

const netEffectiveWind = computed(() =>
    formatNetEffectiveWind(
        props.weather?.avg_effective_wind_kmh,
        formatSpeedKmh,
    ),
);

// --- Top Discipline Highlights ---
const showDisciplineCard = computed<boolean>(
    () => Boolean(props.disciplineTitle) && props.disciplineCells.length > 0,
);

const highlightedDisciplineCells = computed<SnapshotTelemetryCell[]>(() => {
    const limit = showDerivedCard.value && showWeatherCard.value ? 4 : 6;

    return props.disciplineCells.slice(0, limit);
});
</script>

<template>
    <div class="flex h-full flex-col gap-4">
        <!-- 1. Aerobic Efficiency & Pacing Snapshot -->
        <section
            v-if="showDerivedCard && derivedMetrics"
            class="rounded-xl border border-zinc-200/90 bg-white p-4 dark:border-zinc-800/90 dark:bg-[#141417]"
        >
            <div class="mb-3 flex items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="size-1.5 rounded-full bg-emerald-500" />
                    <h2
                        class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Session Snapshot
                    </h2>
                </div>

                <div v-if="decouplingBadge" class="flex items-center gap-1">
                    <span
                        class="rounded border px-1.5 py-0.5 font-mono text-[10px] font-medium"
                        :class="decouplingBadge.badgeClass"
                    >
                        {{ decouplingBadge.label }}
                    </span>
                    <InfoPopover
                        topic="decoupling"
                        label="More info about Aerobic Decoupling"
                    >
                        <div
                            class="rounded-md border border-zinc-200/70 bg-zinc-50 px-2 py-1 font-mono text-[10.5px] text-zinc-700 dark:border-zinc-800 dark:bg-zinc-900/80 dark:text-zinc-300"
                        >
                            This session uses
                            <strong class="text-zinc-900 dark:text-zinc-100">
                                {{ metricMeta.code }}
                            </strong>
                            · {{ metricMeta.basisDescription }}
                        </div>
                    </InfoPopover>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2.5">
                <div
                    v-if="hasDecoupling"
                    class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-2.5 dark:border-zinc-800/70 dark:bg-zinc-900/40"
                >
                    <div
                        class="flex items-center justify-between gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span class="inline-flex min-w-0 items-center gap-1">
                            <span class="truncate">Decoupling</span>
                            <InfoPopover
                                topic="decoupling"
                                label="More info about Aerobic Decoupling"
                            >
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
                        <span class="shrink-0 text-zinc-400 dark:text-zinc-500">
                            {{ metricMeta.code }}
                        </span>
                    </div>
                    <div
                        class="mt-1 font-mono text-base font-semibold tracking-tight tabular-nums"
                        :class="
                            decouplingBadge?.valueClass ??
                            'text-zinc-900 dark:text-zinc-100'
                        "
                    >
                        {{ formattedDecoupling }}
                    </div>
                    <div
                        v-if="
                            derivedMetrics.first_half_ef !== null &&
                            derivedMetrics.second_half_ef !== null
                        "
                        class="mt-0.5 truncate font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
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
                    </div>
                </div>

                <div
                    v-if="hasPacing"
                    class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-2.5 dark:border-zinc-800/70 dark:bg-zinc-900/40"
                >
                    <div
                        class="flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span class="truncate">Split Pacing</span>
                        <InfoPopover topic="pacing_strategy" />
                    </div>
                    <div
                        class="mt-1 font-mono text-base font-semibold tracking-tight text-zinc-900 tabular-nums dark:text-zinc-100"
                    >
                        {{
                            derivedMetrics.split_ratio !== null
                                ? `${formatNumber(derivedMetrics.split_ratio, 3)}×`
                                : '—'
                        }}
                    </div>
                    <div
                        v-if="pacingMeta"
                        class="mt-0.5 truncate font-mono text-[10px] font-medium"
                        :class="pacingMeta.toneClass"
                    >
                        {{ pacingMeta.label }}
                    </div>
                </div>

                <div
                    v-if="hasEf"
                    class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-2.5 dark:border-zinc-800/70 dark:bg-zinc-900/40"
                >
                    <div
                        class="flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span class="truncate">Efficiency Factor</span>
                        <InfoPopover topic="efficiency_factor" />
                    </div>
                    <div
                        class="mt-1 flex items-baseline gap-1 font-mono tabular-nums"
                    >
                        <span
                            class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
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
                            class="text-[10px] text-zinc-500 dark:text-zinc-400"
                        >
                            {{ metricMeta.efUnit }}
                        </span>
                    </div>
                    <div
                        v-if="derivedMetrics.pace_cv_pct !== null"
                        class="mt-0.5 flex items-center gap-1 font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                    >
                        <span class="truncate">
                            {{ formatNumber(derivedMetrics.pace_cv_pct, 1) }}%
                            split CV
                        </span>
                        <InfoPopover topic="pace_cv" />
                    </div>
                </div>

                <div
                    v-if="hasHrSplit"
                    class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-2.5 dark:border-zinc-800/70 dark:bg-zinc-900/40"
                >
                    <div
                        class="flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span class="truncate">HR Intensity</span>
                        <InfoPopover topic="hr_intensity_split" />
                    </div>
                    <StackedBar
                        :segments="hrBarSegments"
                        height-class="h-2"
                        :show-dots="false"
                        legend-class="mt-1.5 flex items-center justify-between gap-1 font-mono text-[10px] tabular-nums"
                        class="mt-2.5"
                    />
                </div>
            </div>
        </section>

        <!-- 2. Compact Weather & Wind Card -->
        <section
            v-if="showWeatherCard"
            :class="
                weather
                    ? 'rounded-xl border border-zinc-200/90 bg-white p-4 dark:border-zinc-800/90 dark:bg-[#141417]'
                    : 'flex items-center justify-between gap-3 rounded-xl border border-dashed border-zinc-300 bg-white/70 p-4 dark:border-zinc-700 dark:bg-[#141417]/70'
            "
        >
            <template v-if="!weather">
                <div class="min-w-0">
                    <p
                        class="font-mono text-xs font-medium text-zinc-700 dark:text-zinc-300"
                    >
                        Historical weather not synced
                    </p>
                    <p
                        class="mt-0.5 font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                    >
                        Fetch route weather &amp; wind from Open-Meteo.
                    </p>
                </div>
                <button
                    type="button"
                    :disabled="syncingWeather"
                    class="inline-flex shrink-0 cursor-pointer items-center gap-1.5 rounded-lg border border-zinc-200/90 bg-white px-2.5 py-1.5 font-mono text-[11px] font-medium text-zinc-800 transition-colors hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700"
                    @click="emit('syncWeather')"
                >
                    <RefreshCw
                        :class="['size-3', syncingWeather && 'animate-spin']"
                    />
                    {{ syncingWeather ? 'Fetching...' : 'Fetch Weather' }}
                </button>
            </template>

            <template v-else>
                <div class="mb-2.5 flex items-center justify-between gap-2">
                    <div class="flex min-w-0 items-center gap-2">
                        <component
                            :is="weatherIconComponent"
                            class="size-3.5 shrink-0 text-sky-500 dark:text-sky-400"
                        />
                        <h2
                            class="truncate font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Weather · {{ weather.condition }}
                        </h2>
                    </div>

                    <a
                        href="https://open-meteo.com/"
                        target="_blank"
                        rel="noopener noreferrer"
                        title="Weather data by Open-Meteo.com (CC BY 4.0)"
                        class="shrink-0 font-mono text-[10px] text-zinc-400 transition-colors hover:text-zinc-700 dark:text-zinc-500 dark:hover:text-zinc-200"
                    >
                        {{ samplingMeta || 'Open-Meteo' }}
                    </a>
                </div>

                <div class="grid grid-cols-3 gap-2 font-mono tabular-nums">
                    <div class="min-w-0">
                        <div
                            class="text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Temp
                        </div>
                        <div
                            class="mt-0.5 flex flex-wrap items-baseline gap-x-1 text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            <span>{{
                                formatTemp(weather.temperature_c, 0)
                            }}</span>
                            <span
                                v-if="weather.apparent_temperature_c !== null"
                                class="text-[10px] font-normal text-zinc-400 dark:text-zinc-500"
                            >
                                feels
                                {{
                                    formatTemp(
                                        weather.apparent_temperature_c,
                                        0,
                                    )
                                }}
                            </span>
                        </div>
                    </div>

                    <div class="min-w-0">
                        <div
                            class="text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Wind
                        </div>
                        <div
                            class="mt-0.5 flex items-center gap-1 text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            <span class="truncate">{{
                                formatSpeedKmh(weather.wind_speed_kmh, 0)
                            }}</span>
                            <span
                                v-if="windCompass !== '—'"
                                class="text-[10px] font-medium text-sky-600 dark:text-sky-400"
                            >
                                {{ windCompass }}
                            </span>
                            <svg
                                v-if="windBlowingToDeg !== null"
                                viewBox="0 0 24 24"
                                aria-hidden="true"
                                class="size-3 shrink-0 text-sky-500 dark:text-sky-400"
                                :style="{
                                    transform: `rotate(${windBlowingToDeg}deg)`,
                                }"
                            >
                                <path
                                    d="M12 3L17.5 12.5L13.5 11.5V20.5H10.5V11.5L6.5 12.5L12 3Z"
                                    fill="currentColor"
                                />
                            </svg>
                        </div>
                    </div>

                    <div class="min-w-0">
                        <div
                            class="text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Humidity
                        </div>
                        <div
                            class="mt-0.5 flex flex-wrap items-baseline gap-x-1 text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            <span>{{
                                weather.humidity_pct !== null
                                    ? `${Math.round(weather.humidity_pct)}%`
                                    : '—'
                            }}</span>
                            <span
                                v-if="weather.dew_point_c !== null"
                                class="text-[10px] font-normal text-zinc-400 dark:text-zinc-500"
                            >
                                dew {{ formatTemp(weather.dew_point_c, 0) }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Wind Impact Bar (or Precipitation/Cloud fallback) -->
                <div v-if="hasWindImpact" class="mt-3">
                    <StackedBar
                        :segments="windImpactBarSegments"
                        height-class="h-1.5"
                        track-class="bg-zinc-100 dark:bg-zinc-800"
                        :show-legend="false"
                        :aria-label="`${windImpactSegments.head}% headwind, ${windImpactSegments.cross}% crosswind, ${windImpactSegments.tail}% tailwind`"
                    />
                    <div
                        class="mt-1.5 flex items-center justify-between gap-2 font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                    >
                        <span class="inline-flex items-center gap-1">
                            <span>
                                {{ windImpactSegments.head }}% Head ·
                                {{ windImpactSegments.cross }}% Cross ·
                                {{ windImpactSegments.tail }}% Tail
                            </span>
                            <InfoPopover topic="wind_impact" />
                        </span>
                        <span
                            v-if="netEffectiveWind"
                            class="font-medium"
                            :class="netEffectiveWind.toneClass"
                        >
                            Net {{ netEffectiveWind.text }}
                        </span>
                    </div>
                </div>
                <div
                    v-else-if="
                        weather.cloud_cover_pct !== null ||
                        weather.precipitation_mm !== null
                    "
                    class="mt-2.5 flex items-center justify-between font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                >
                    <span v-if="weather.cloud_cover_pct !== null">
                        Cloud {{ Math.round(weather.cloud_cover_pct) }}%
                    </span>
                    <span v-if="weather.precipitation_mm !== null">
                        Precip {{ formatPrecip(weather.precipitation_mm) }}
                    </span>
                </div>
            </template>
        </section>

        <!-- 3. Top Discipline Highlights -->
        <section
            v-if="showDisciplineCard"
            class="flex-1 rounded-xl border border-zinc-200/90 bg-white p-4 dark:border-zinc-800/90 dark:bg-[#141417]"
        >
            <div class="mb-2.5 flex items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span
                        class="size-1.5 rounded-full"
                        :style="{ backgroundColor: accentHex }"
                    />
                    <h2
                        class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        {{ disciplineTitle }}
                    </h2>
                </div>

                <button
                    type="button"
                    class="inline-flex cursor-pointer items-center gap-1 font-mono text-[10px] text-zinc-400 transition-colors hover:text-zinc-900 dark:text-zinc-500 dark:hover:text-zinc-100"
                    @click="emit('viewAllStats')"
                >
                    <span>All stats</span>
                    <ArrowRight class="size-2.5" />
                </button>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div
                    v-for="cell in highlightedDisciplineCells"
                    :key="cell.label"
                    class="rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 px-2.5 py-2 dark:border-zinc-800/70 dark:bg-zinc-900/40"
                >
                    <div
                        class="flex items-center gap-1 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <span class="truncate">{{ cell.label }}</span>
                        <InfoPopover
                            v-if="cell.infoTopic"
                            :topic="cell.infoTopic"
                        />
                    </div>
                    <div
                        class="mt-0.5 font-mono text-sm font-semibold text-zinc-900 tabular-nums dark:text-zinc-100"
                    >
                        {{ cell.value }}
                    </div>
                    <div
                        v-if="cell.sub"
                        class="mt-0.5 truncate font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                    >
                        {{ cell.sub }}
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
