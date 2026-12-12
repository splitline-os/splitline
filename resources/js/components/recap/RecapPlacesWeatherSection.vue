<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CloudRain,
    MapPin,
    Snowflake,
    Sun,
    Wind,
} from '@lucide/vue';
import { type Component, computed } from 'vue';
import {
    formatDurationHuman,
    formatNumber,
    formatShortDate,
} from '@/lib/format';
import { useUnits } from '@/lib/units';
import { show as showActivity } from '@/routes/activities';
import type {
    RecapPlaces,
    RecapWeather,
    RecapWeatherExtreme,
} from '@/types/recap';

const props = defineProps<{
    selectedYear: number;
    places: RecapPlaces;
    weather: RecapWeather;
}>();

const {
    formatDistanceCompact,
    formatPrecip,
    formatSpeedKmh,
    formatTemp,
    tempFromC,
    tempUnit,
} = useUnits();

const hasPlaces = computed<boolean>(() => props.places.total_places > 0);
const hasWeather = computed<boolean>(() => props.weather.sample_count > 0);

const temperatureSpan = computed<{
    coldestC: number;
    hottestC: number;
    spreadLabel: string;
} | null>(() => {
    const coldest = props.weather.coldest_activity?.temperature_c;
    const hottest = props.weather.hottest_activity?.temperature_c;

    if (
        coldest === null ||
        coldest === undefined ||
        hottest === null ||
        hottest === undefined ||
        !Number.isFinite(coldest) ||
        !Number.isFinite(hottest)
    ) {
        return null;
    }

    const spreadConverted = Math.abs(tempFromC(hottest) - tempFromC(coldest));

    return {
        coldestC: coldest,
        hottestC: hottest,
        spreadLabel: `${formatNumber(spreadConverted, 1)}${tempUnit.value} spread`,
    };
});

interface WeatherCardItem {
    key: string;
    label: string;
    icon: Component;
    iconClass: string;
    extreme: RecapWeatherExtreme | null;
    value: string | null;
    emptyText: string;
}

const weatherCards = computed<WeatherCardItem[]>(() => {
    const w = props.weather;

    return [
        {
            key: 'coldest',
            label: 'Coldest',
            icon: Snowflake,
            iconClass: 'text-sky-500',
            extreme: w.coldest_activity,
            value: w.coldest_activity
                ? formatTemp(w.coldest_activity.temperature_c, 1)
                : null,
            emptyText: '—',
        },
        {
            key: 'hottest',
            label: 'Hottest',
            icon: Sun,
            iconClass: 'text-amber-500',
            extreme: w.hottest_activity,
            value: w.hottest_activity
                ? formatTemp(w.hottest_activity.temperature_c, 1)
                : null,
            emptyText: '—',
        },
        {
            key: 'windiest',
            label: 'Windiest',
            icon: Wind,
            iconClass: 'text-teal-500',
            extreme: w.windiest_activity,
            value: w.windiest_activity
                ? formatSpeedKmh(w.windiest_activity.wind_speed_kmh, 1)
                : null,
            emptyText: '—',
        },
        {
            key: 'wettest',
            label: 'Wettest',
            icon: CloudRain,
            iconClass: 'text-indigo-500',
            extreme: w.wettest_activity,
            value: w.wettest_activity
                ? formatPrecip(w.wettest_activity.precipitation_mm)
                : null,
            emptyText:
                w.precipitation_sample_count > 0 ? 'No rain recorded' : '—',
        },
    ];
});
</script>

<template>
    <section class="grid gap-4 xl:grid-cols-12">
        <div
            v-if="hasPlaces"
            :class="[
                'rounded-xl border border-zinc-200/90 bg-white p-5 dark:border-zinc-800/80 dark:bg-[#141417]',
                hasWeather ? 'xl:col-span-6' : 'xl:col-span-12',
            ]"
        >
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2
                    class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Places
                </h2>

                <span
                    class="inline-flex items-center gap-1 rounded-full border border-emerald-500/25 bg-emerald-500/10 px-2.5 py-0.5 font-mono text-[10px] font-medium text-emerald-700 tabular-nums dark:text-emerald-300"
                >
                    <MapPin class="size-3" />
                    {{ formatNumber(places.total_places) }}
                    {{ places.total_places === 1 ? 'place' : 'places' }}
                </span>
            </div>

            <div
                :class="[
                    'grid gap-2.5 sm:grid-cols-2',
                    !hasWeather ? 'lg:grid-cols-3' : '',
                ]"
            >
                <div
                    v-for="place in places.top_places"
                    :key="place.name"
                    class="relative overflow-hidden rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 py-3 pr-3.5 pl-4 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                >
                    <div
                        class="absolute inset-y-0 left-0 w-1"
                        :style="{
                            backgroundColor:
                                place.top_sport_accent || '#10b981',
                        }"
                    />

                    <div class="flex items-start justify-between gap-2">
                        <p
                            class="truncate text-sm font-semibold tracking-tight text-zinc-950 dark:text-white"
                            :title="place.name"
                        >
                            {{ place.name }}
                        </p>

                        <span
                            class="shrink-0 rounded-sm border border-zinc-300/80 bg-white px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-zinc-500 uppercase dark:border-zinc-700/80 dark:bg-zinc-950/80 dark:text-zinc-400"
                            :title="
                                place.first_month === place.last_month
                                    ? `${place.first_month} ${selectedYear}`
                                    : `${place.months_count} ${place.months_count === 1 ? 'month' : 'months'} (${place.first_month}-${place.last_month} ${selectedYear})`
                            "
                        >
                            {{
                                place.first_month === place.last_month
                                    ? place.first_month
                                    : `${place.first_month}-${place.last_month}`
                            }}
                        </span>
                    </div>

                    <div
                        class="mt-2.5 flex items-center justify-between border-t border-dashed border-zinc-200/90 pt-2 font-mono text-[11px] text-zinc-500 tabular-nums dark:border-zinc-800 dark:text-zinc-400"
                    >
                        <span>
                            {{ formatNumber(place.count) }}
                            {{ place.count === 1 ? 'session' : 'sessions' }}
                        </span>
                        <span
                            class="font-semibold text-zinc-700 dark:text-zinc-200"
                        >
                            {{
                                place.distance_meters > 0
                                    ? formatDistanceCompact(
                                          place.distance_meters,
                                          1,
                                      )
                                    : formatDurationHuman(
                                          place.duration_seconds,
                                      )
                            }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <div
            v-if="hasWeather"
            :class="[
                'rounded-xl border border-zinc-200/90 bg-white p-5 dark:border-zinc-800/80 dark:bg-[#141417]',
                hasPlaces ? 'xl:col-span-6' : 'xl:col-span-12',
            ]"
        >
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2
                    class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Weather Extremes
                </h2>

                <span
                    class="inline-flex items-center gap-1 rounded-full border border-sky-500/25 bg-sky-500/10 px-2.5 py-0.5 font-mono text-[10px] font-medium text-sky-700 tabular-nums dark:text-sky-300"
                >
                    <CloudRain class="size-3" />
                    {{ formatNumber(weather.rainy_sessions_count) }} rainy
                    {{
                        weather.rainy_sessions_count === 1
                            ? 'session'
                            : 'sessions'
                    }}
                </span>
            </div>

            <div
                v-if="temperatureSpan"
                class="mb-3.5 flex items-center justify-between gap-2 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 px-3.5 py-2.5 font-mono text-xs tabular-nums dark:border-zinc-800/80 dark:bg-zinc-900/50"
            >
                <span class="font-semibold text-sky-600 dark:text-sky-400">
                    {{ formatTemp(temperatureSpan.coldestC, 1) }}
                </span>
                <span
                    class="rounded-full border border-zinc-200/90 bg-white px-2 py-0.5 text-[10px] font-medium text-zinc-600 dark:border-zinc-700/80 dark:bg-zinc-950/80 dark:text-zinc-300"
                >
                    {{ temperatureSpan.spreadLabel }}
                </span>
                <span class="font-semibold text-amber-600 dark:text-amber-400">
                    {{ formatTemp(temperatureSpan.hottestC, 1) }}
                </span>
            </div>

            <div
                :class="[
                    'grid gap-2.5 sm:grid-cols-2',
                    !hasPlaces ? 'lg:grid-cols-4' : '',
                ]"
            >
                <div
                    v-for="card in weatherCards"
                    :key="card.key"
                    class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/70 p-3.5 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                >
                    <div class="flex items-center justify-between">
                        <span
                            class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            {{ card.label }}
                        </span>
                        <component
                            :is="card.icon"
                            :class="['size-3.5', card.iconClass]"
                        />
                    </div>
                    <template v-if="card.extreme && card.value">
                        <p
                            class="mt-1.5 text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                        >
                            {{ card.value }}
                        </p>
                        <Link
                            :href="showActivity.url(card.extreme.activity_id)"
                            prefetch
                            class="mt-1 inline-flex max-w-full items-center gap-1 text-xs font-medium text-zinc-700 hover:text-emerald-600 dark:text-zinc-300 dark:hover:text-emerald-400"
                        >
                            <span class="truncate">{{
                                card.extreme.activity_name
                            }}</span>
                            <ArrowUpRight class="size-3 shrink-0" />
                        </Link>
                        <p
                            class="mt-0.5 truncate font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                        >
                            {{ formatShortDate(card.extreme.date) }} ·
                            {{ card.extreme.condition }}
                        </p>
                    </template>
                    <p
                        v-else
                        class="mt-2 font-mono text-xs text-zinc-400 dark:text-zinc-500"
                    >
                        {{ card.emptyText }}
                    </p>
                </div>
            </div>
        </div>
    </section>
</template>
