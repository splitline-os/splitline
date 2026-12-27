<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Activity,
    ArrowUpRight,
    Bike,
    Clock,
    Footprints,
    Medal,
    Mountain,
    Zap,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import SportFilterPills from '@/components/SportFilterPills.vue';
import {
    formatDateWithYear,
    formatDurationClock,
    formatDurationHuman,
    formatNumber,
    formatShortDate,
} from '@/lib/format';
import { useSports } from '@/lib/sports';
import { useUnits } from '@/lib/units';
import { show as showActivity } from '@/routes/activities';
import { index as recordsIndex } from '@/routes/records';
import type {
    CyclingPbRow,
    HeadlineRecordItem,
    PersonalBestsPageProps,
    PowerPbRow,
    RunningPbRow,
} from '@/types/records';

const props = defineProps<PersonalBestsPageProps>();

const {
    formatDistance,
    formatDistanceCompact,
    formatElevation,
    formatPaceFromSecondsPerKm,
    formatSpeed,
    formatWeight,
} = useUnits();

const { getSportMeta, resolveActivitySportKey } = useSports();

const showAllRunningDistances = ref<boolean>(false);
const showAllCyclingDistances = ref<boolean>(false);

const activeSportMeta = computed(() =>
    props.selected_sport !== null ? getSportMeta(props.selected_sport) : null,
);

const runningMeta = computed(() =>
    activeSportMeta.value !== null && props.running.visible
        ? activeSportMeta.value
        : getSportMeta('running'),
);

const cyclingMeta = computed(() =>
    activeSportMeta.value !== null && props.cycling.visible
        ? activeSportMeta.value
        : getSportMeta('cycling'),
);

const isSeasonView = computed<boolean>(() => props.selected_year !== null);

const hasActiveFilter = computed<boolean>(
    () => props.selected_year !== null || props.selected_sport !== null,
);

const pageTitle = computed<string>(() => {
    const parts: string[] = [];

    if (props.selected_year !== null) {
        parts.push(String(props.selected_year));
    }

    if (activeSportMeta.value !== null) {
        parts.push(activeSportMeta.value.label);
    }

    parts.push('Personal Bests');

    return parts.join(' ');
});

const kickerText = computed<string>(() => {
    const scope =
        activeSportMeta.value !== null
            ? activeSportMeta.value.label
            : 'All-Sports';

    if (props.selected_year !== null) {
        return `${props.selected_year} · ${scope} Season Bests`;
    }

    return `${scope} Trophy Sheet`;
});

const recentYearPills = computed<number[]>(() =>
    props.available_years.slice(0, 3),
);

const olderYears = computed<number[]>(() => props.available_years.slice(3));

const selectedOlderYear = computed<string>(() => {
    if (
        props.selected_year !== null &&
        olderYears.value.includes(props.selected_year)
    ) {
        return String(props.selected_year);
    }

    return '';
});

const headlinesGridClass = computed<string>(() => {
    const count = props.headlines.length;

    if (count <= 1) {
        return 'grid grid-cols-1 gap-3.5';
    }

    if (count === 2) {
        return 'grid grid-cols-1 gap-3.5 sm:grid-cols-2';
    }

    if (count === 3) {
        return 'grid grid-cols-1 gap-3.5 sm:grid-cols-2 lg:grid-cols-3';
    }

    return 'grid grid-cols-1 gap-3.5 sm:grid-cols-2 lg:grid-cols-4';
});

const visibleRunningRows = computed<RunningPbRow[]>(() => {
    if (showAllRunningDistances.value || props.summary.running_achieved === 0) {
        return props.running.distances;
    }

    return props.running.distances.filter((row) => row.best !== null);
});

const hasHiddenRunningRows = computed<boolean>(
    () =>
        props.summary.running_achieved > 0 &&
        props.summary.running_achieved < props.summary.running_total,
);

const visibleCyclingRows = computed<CyclingPbRow[]>(() => {
    if (showAllCyclingDistances.value || props.summary.cycling_achieved === 0) {
        return props.cycling.distances;
    }

    return props.cycling.distances.filter((row) => row.best !== null);
});

const hasHiddenCyclingRows = computed<boolean>(
    () =>
        props.summary.cycling_achieved > 0 &&
        props.summary.cycling_achieved < props.summary.cycling_total,
);

const achievedPowerRows = computed<PowerPbRow[]>(() =>
    props.power.durations.filter((row) => row.best !== null),
);

const showRunningTable = computed<boolean>(
    () => props.running.visible && props.summary.running_achieved > 0,
);

const showCyclingTable = computed<boolean>(
    () => props.cycling.visible && props.summary.cycling_achieved > 0,
);

const showPowerTable = computed<boolean>(
    () => props.power.visible && props.summary.power_achieved > 0,
);

const runningSectionTitle = computed<string>(() =>
    activeSportMeta.value !== null && props.running.visible
        ? `${activeSportMeta.value.label} Best Efforts`
        : 'Running Best Efforts',
);

const cyclingSectionTitle = computed<string>(() =>
    activeSportMeta.value !== null && props.cycling.visible
        ? `${activeSportMeta.value.label} Best Efforts`
        : 'Cycling Best Efforts',
);

const subtitleParts = computed<string[]>(() => {
    const parts: string[] = [];

    if (props.summary.running_achieved > 0) {
        parts.push(
            `${props.summary.running_achieved} running ${props.summary.running_achieved === 1 ? 'distance' : 'distances'}`,
        );
    }

    if (props.summary.cycling_achieved > 0) {
        parts.push(
            `${props.summary.cycling_achieved} cycling ${props.summary.cycling_achieved === 1 ? 'distance' : 'distances'}`,
        );
    }

    if (props.summary.power_achieved > 0) {
        parts.push(
            `${props.summary.power_achieved} peak power ${props.summary.power_achieved === 1 ? 'mark' : 'marks'}`,
        );
    }

    if (parts.length === 0 && props.summary.headline_count > 0) {
        parts.push(
            `${props.summary.headline_count} headline ${props.summary.headline_count === 1 ? 'record' : 'records'}`,
        );
    }

    return parts;
});

function navigateWithFilters(
    nextYear: number | null,
    nextSport: string | null,
): void {
    const query: Record<string, string> = {};

    if (nextYear !== null) {
        query.year = String(nextYear);
    }

    if (nextSport !== null && nextSport !== '' && nextSport !== 'all') {
        query.sport = nextSport;
    }

    const url =
        Object.keys(query).length > 0
            ? recordsIndex.url({ query })
            : recordsIndex.url();

    router.get(
        url,
        {},
        {
            preserveScroll: true,
            preserveState: true,
        },
    );
}

function selectYear(year: number | null): void {
    if (year === props.selected_year) {
        return;
    }

    navigateWithFilters(year, props.selected_sport);
}

function selectSport(sport: string | null): void {
    const normalized = sport === '' || sport === 'all' ? null : sport;

    if (normalized === props.selected_sport) {
        return;
    }

    navigateWithFilters(props.selected_year, normalized);
}

function resetFilters(): void {
    navigateWithFilters(null, null);
}

function onOlderYearSelect(event: Event): void {
    const target = event.target as HTMLSelectElement | null;
    const raw = target?.value ?? '';

    if (raw === '') {
        return;
    }

    const parsed = Number.parseInt(raw, 10);

    if (Number.isFinite(parsed)) {
        selectYear(parsed);
    }
}

function formatEffortTime(seconds: number): string {
    if (!Number.isFinite(seconds) || seconds < 0) {
        return '—';
    }

    if (seconds < 60) {
        return `${Math.round(seconds)}s`;
    }

    return formatDurationClock(seconds);
}

function headlineMetricValue(item: HeadlineRecordItem): string {
    switch (item.key) {
        case 'longest_run':
        case 'longest_ride':
        case 'longest_distance':
            return formatDistance(item.distance_meters, 1);
        case 'biggest_climb':
            return formatElevation(item.elevation_gain);
        case 'longest_session':
            return formatDurationHuman(item.duration_seconds);
    }
}

function headlineSecondaryMeta(item: HeadlineRecordItem): string {
    switch (item.key) {
        case 'longest_run':
        case 'longest_ride':
        case 'longest_distance':
            return formatDurationHuman(item.duration_seconds);
        case 'biggest_climb':
            return item.distance_meters > 0
                ? formatDistanceCompact(item.distance_meters)
                : formatDurationHuman(item.duration_seconds);
        case 'longest_session':
            return item.distance_meters > 0
                ? formatDistanceCompact(item.distance_meters)
                : formatDateWithYear(item.achieved_at);
    }
}

function headlineAccentHex(item: HeadlineRecordItem): string {
    const sportKey = resolveActivitySportKey(
        item.sport_category,
        item.effective_discipline,
    );

    return getSportMeta(sportKey).accent_hex;
}
</script>

<template>
    <div class="space-y-6 pb-10">
        <Head :title="pageTitle" />

        <!-- Header & Timeframe Selector -->
        <header
            class="flex flex-col gap-4 rounded-xl border border-zinc-200/90 bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-800/90 dark:bg-[#141417]"
        >
            <div>
                <p
                    class="font-mono text-[10px] font-medium tracking-widest text-amber-600 uppercase dark:text-amber-400"
                >
                    {{ kickerText }}
                </p>
                <div class="mt-0.5 flex items-center gap-2.5">
                    <h1
                        class="text-xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50"
                    >
                        Personal Bests
                    </h1>
                </div>
                <p
                    v-if="subtitleParts.length > 0"
                    class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400"
                >
                    {{ subtitleParts.join(' · ') }}
                </p>
            </div>

            <!-- All-Time / Year Switcher -->
            <div
                v-if="available_years.length > 0"
                class="flex flex-wrap items-center gap-2"
            >
                <div
                    class="inline-flex flex-wrap items-center rounded-lg border border-zinc-200/90 bg-[#f7f7f5] p-0.5 dark:border-zinc-800 dark:bg-zinc-900/60"
                    role="tablist"
                    aria-label="Personal bests timeframe"
                >
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="selected_year === null"
                        class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium transition-colors"
                        :class="
                            selected_year === null
                                ? 'bg-white text-zinc-950 shadow-xs dark:bg-zinc-800 dark:text-zinc-100'
                                : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                        "
                        @click="selectYear(null)"
                    >
                        All-Time
                    </button>

                    <button
                        v-for="yr in recentYearPills"
                        :key="yr"
                        type="button"
                        role="tab"
                        :aria-selected="selected_year === yr"
                        class="cursor-pointer rounded-md px-2.5 py-1 font-mono text-[11px] font-medium tabular-nums transition-colors"
                        :class="
                            selected_year === yr
                                ? 'bg-white text-zinc-950 shadow-xs dark:bg-zinc-800 dark:text-zinc-100'
                                : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                        "
                        @click="selectYear(yr)"
                    >
                        {{ yr }}
                    </button>
                </div>

                <select
                    v-if="olderYears.length > 0"
                    :value="selectedOlderYear"
                    aria-label="Select earlier year"
                    class="h-7.5 cursor-pointer rounded-lg border border-zinc-200/90 bg-white px-2.5 font-mono text-[11px] text-zinc-700 tabular-nums focus:border-amber-500 focus:outline-none dark:border-zinc-800/90 dark:bg-zinc-900 dark:text-zinc-200"
                    @change="onOlderYearSelect"
                >
                    <option value="">Earlier…</option>
                    <option
                        v-for="yr in olderYears"
                        :key="yr"
                        :value="String(yr)"
                    >
                        {{ yr }}
                    </option>
                </select>
            </div>
        </header>

        <!-- Sport Filter Bar -->
        <SportFilterPills
            v-if="available_sports.length > 0"
            :options="available_sports"
            :selected="selected_sport"
            all-label="All Sports"
            size="md"
            label-mode="full"
            aria-label="Filter personal bests by sport"
            @select="selectSport"
        />

        <!-- Empty State -->
        <section
            v-if="!has_any_records"
            class="flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300/90 bg-white px-6 py-16 text-center dark:border-zinc-800 dark:bg-[#141417]"
        >
            <Medal class="size-8 text-zinc-400 dark:text-zinc-500" />
            <h2
                class="mt-3 text-base font-semibold text-zinc-900 dark:text-zinc-100"
            >
                {{
                    hasActiveFilter
                        ? 'No personal bests match these filters'
                        : 'No personal bests yet'
                }}
            </h2>
            <p class="mt-1 max-w-md text-xs text-zinc-500 dark:text-zinc-400">
                {{
                    hasActiveFilter
                        ? 'Try switching back to All Sports or All-Time to view your full trophy sheet.'
                        : 'Sync activities with GPS or power streams to populate your running, cycling, and power records.'
                }}
            </p>
            <button
                v-if="hasActiveFilter"
                type="button"
                class="mt-4 cursor-pointer rounded-lg border border-zinc-200/90 bg-[#f7f7f5] px-3 py-1.5 font-mono text-xs font-medium text-zinc-800 transition-colors hover:bg-zinc-200/70 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700"
                @click="resetFilters"
            >
                Reset Filters
            </button>
        </section>

        <template v-else>
            <!-- Headline Endurance Records Strip -->
            <section v-if="headlines.length > 0" :class="headlinesGridClass">
                <Link
                    v-for="item in headlines"
                    :key="item.key"
                    :href="showActivity.url(item.activity_id)"
                    prefetch
                    class="group flex flex-col justify-between rounded-xl border border-zinc-200/90 bg-white p-4 transition-colors hover:border-zinc-300 dark:border-zinc-800/90 dark:bg-[#141417] dark:hover:border-zinc-700"
                >
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span
                                class="inline-flex items-center gap-1.5 font-mono text-[10px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                <Footprints
                                    v-if="item.key === 'longest_run'"
                                    class="size-3.5 shrink-0"
                                    :style="{
                                        color: headlineAccentHex(item),
                                    }"
                                />
                                <Bike
                                    v-else-if="item.key === 'longest_ride'"
                                    class="size-3.5 shrink-0"
                                    :style="{
                                        color: headlineAccentHex(item),
                                    }"
                                />
                                <Mountain
                                    v-else-if="item.key === 'biggest_climb'"
                                    class="size-3.5 shrink-0"
                                    :style="{
                                        color: headlineAccentHex(item),
                                    }"
                                />
                                <Clock
                                    v-else-if="item.key === 'longest_session'"
                                    class="size-3.5 shrink-0"
                                    :style="{
                                        color: headlineAccentHex(item),
                                    }"
                                />
                                <Activity
                                    v-else
                                    class="size-3.5 shrink-0"
                                    :style="{
                                        color: headlineAccentHex(item),
                                    }"
                                />
                                {{ item.label }}
                            </span>

                            <span
                                v-if="isSeasonView && item.is_all_time_pb"
                                class="rounded bg-amber-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-amber-700 uppercase dark:text-amber-400"
                            >
                                All-Time
                            </span>
                            <ArrowUpRight
                                v-else
                                class="size-3.5 text-zinc-300 transition-colors group-hover:text-zinc-600 dark:text-zinc-600 dark:group-hover:text-zinc-300"
                            />
                        </div>

                        <p
                            class="mt-2 font-mono text-2xl font-semibold tracking-tight text-zinc-950 tabular-nums dark:text-zinc-50"
                        >
                            {{ headlineMetricValue(item) }}
                        </p>
                    </div>

                    <div
                        class="mt-3 flex items-center justify-between gap-2 border-t border-zinc-100 pt-2.5 text-[11px] dark:border-zinc-800/80"
                    >
                        <span
                            class="truncate font-medium text-zinc-700 group-hover:text-zinc-950 dark:text-zinc-300 dark:group-hover:text-white"
                        >
                            {{ item.activity_name }}
                        </span>
                        <span
                            class="shrink-0 font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                        >
                            {{ headlineSecondaryMeta(item) }} ·
                            {{ formatShortDate(item.achieved_at) }}
                        </span>
                    </div>
                </Link>
            </section>

            <!-- Consistent Full-Width PB Tables Stack -->
            <div class="space-y-5">
                <!-- Running Distance PBs -->
                <section
                    v-if="showRunningTable"
                    class="overflow-hidden rounded-xl border border-zinc-200/90 bg-white dark:border-zinc-800/90 dark:bg-[#141417]"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 px-5 py-3.5 dark:border-zinc-800/80"
                    >
                        <div class="flex items-center gap-2">
                            <Footprints
                                class="size-4 shrink-0"
                                :style="{ color: runningMeta.accent_hex }"
                            />
                            <h2
                                class="text-sm font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                            >
                                {{ runningSectionTitle }}
                            </h2>
                            <span
                                class="rounded-full bg-zinc-100 px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:bg-zinc-800 dark:text-zinc-400"
                            >
                                {{ summary.running_achieved }} /
                                {{ summary.running_total }}
                            </span>
                        </div>

                        <div class="flex items-center gap-2.5">
                            <button
                                v-if="hasHiddenRunningRows"
                                type="button"
                                class="cursor-pointer rounded-md border border-zinc-200/90 bg-[#f7f7f5] px-2 py-1 font-mono text-[10px] font-medium text-zinc-600 transition-colors hover:border-zinc-300 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-400 dark:hover:border-zinc-700 dark:hover:text-zinc-100"
                                @click="
                                    showAllRunningDistances =
                                        !showAllRunningDistances
                                "
                            >
                                {{
                                    showAllRunningDistances
                                        ? 'Achieved only'
                                        : `Show all ${summary.running_total}`
                                }}
                            </button>

                            <Link
                                :href="running.board_href"
                                prefetch
                                class="inline-flex items-center gap-1 font-mono text-[11px] font-medium text-zinc-500 transition-colors hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                            >
                                Best Efforts Board
                                <ArrowUpRight class="size-3.5" />
                            </Link>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table
                            class="w-full text-left text-sm tabular-nums sm:table-fixed"
                        >
                            <thead
                                class="border-b border-zinc-200/70 bg-[#f7f7f5]/80 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/70 dark:bg-zinc-900/40 dark:text-zinc-400"
                            >
                                <tr>
                                    <th
                                        class="px-5 py-2.5 font-medium sm:w-[220px]"
                                    >
                                        Distance
                                    </th>
                                    <th
                                        class="px-3 py-2.5 font-medium sm:w-[170px]"
                                    >
                                        Best Time
                                    </th>
                                    <th
                                        class="px-3 py-2.5 text-right font-medium sm:w-[130px]"
                                    >
                                        Pace
                                    </th>
                                    <th
                                        class="hidden px-5 py-2.5 font-medium sm:table-cell"
                                    >
                                        Activity
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-zinc-100 dark:divide-zinc-800/70"
                            >
                                <tr
                                    v-for="row in visibleRunningRows"
                                    :key="row.key"
                                    class="transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                                >
                                    <td
                                        class="px-5 py-2.5 font-medium whitespace-nowrap text-zinc-900 dark:text-zinc-100"
                                    >
                                        {{ row.label }}
                                    </td>

                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <div
                                            v-if="row.best !== null"
                                            class="inline-flex items-center gap-1.5"
                                        >
                                            <Link
                                                :href="
                                                    showActivity.url(
                                                        row.best.activity_id,
                                                    )
                                                "
                                                prefetch
                                                class="font-mono text-sm font-semibold text-sky-600 underline-offset-2 transition-colors hover:text-sky-500 hover:underline dark:text-sky-400 dark:hover:text-sky-300"
                                            >
                                                {{
                                                    formatEffortTime(
                                                        row.best
                                                            .effective_seconds,
                                                    )
                                                }}
                                            </Link>

                                            <span
                                                v-if="
                                                    isSeasonView &&
                                                    row.best.is_all_time_pb
                                                "
                                                title="All-time personal best"
                                                class="rounded bg-amber-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-amber-700 uppercase dark:text-amber-400"
                                            >
                                                PR
                                            </span>

                                            <span
                                                v-if="
                                                    row.best
                                                        .override_seconds !==
                                                    null
                                                "
                                                title="Manual time override applied"
                                                class="rounded bg-zinc-100 px-1 py-0.5 font-mono text-[9px] text-zinc-500 uppercase dark:bg-zinc-800 dark:text-zinc-400"
                                            >
                                                Edited
                                            </span>
                                        </div>
                                        <span
                                            v-else
                                            class="font-mono text-xs text-zinc-300 dark:text-zinc-600"
                                        >
                                            —
                                        </span>
                                    </td>

                                    <td
                                        class="px-3 py-2.5 text-right font-mono text-xs whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                                    >
                                        <template v-if="row.best !== null">
                                            {{
                                                formatPaceFromSecondsPerKm(
                                                    row.best
                                                        .pace_seconds_per_km,
                                                )
                                            }}
                                        </template>
                                        <span
                                            v-else
                                            class="text-zinc-300 dark:text-zinc-600"
                                        >
                                            —
                                        </span>
                                    </td>

                                    <td
                                        class="hidden px-5 py-2.5 sm:table-cell"
                                    >
                                        <Link
                                            v-if="row.best !== null"
                                            :href="
                                                showActivity.url(
                                                    row.best.activity_id,
                                                )
                                            "
                                            prefetch
                                            class="group flex items-baseline justify-between gap-3 text-xs"
                                        >
                                            <span
                                                class="truncate text-zinc-700 transition-colors group-hover:text-zinc-950 dark:text-zinc-300 dark:group-hover:text-white"
                                            >
                                                {{ row.best.activity_name }}
                                            </span>
                                            <span
                                                class="shrink-0 font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                                            >
                                                {{
                                                    formatDateWithYear(
                                                        row.best.achieved_at,
                                                    )
                                                }}
                                            </span>
                                        </Link>
                                        <span
                                            v-else
                                            class="font-mono text-[11px] text-zinc-300 dark:text-zinc-600"
                                        >
                                            Not recorded
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Cycling Distance PBs -->
                <section
                    v-if="showCyclingTable"
                    class="overflow-hidden rounded-xl border border-zinc-200/90 bg-white dark:border-zinc-800/90 dark:bg-[#141417]"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 px-5 py-3.5 dark:border-zinc-800/80"
                    >
                        <div class="flex items-center gap-2">
                            <Bike
                                class="size-4 shrink-0"
                                :style="{ color: cyclingMeta.accent_hex }"
                            />
                            <h2
                                class="text-sm font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                            >
                                {{ cyclingSectionTitle }}
                            </h2>
                            <span
                                class="rounded-full bg-zinc-100 px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-600 tabular-nums dark:bg-zinc-800 dark:text-zinc-400"
                            >
                                {{ summary.cycling_achieved }} /
                                {{ summary.cycling_total }}
                            </span>
                        </div>

                        <div class="flex items-center gap-2.5">
                            <button
                                v-if="hasHiddenCyclingRows"
                                type="button"
                                class="cursor-pointer rounded-md border border-zinc-200/90 bg-[#f7f7f5] px-2 py-1 font-mono text-[10px] font-medium text-zinc-600 transition-colors hover:border-zinc-300 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-400 dark:hover:border-zinc-700 dark:hover:text-zinc-100"
                                @click="
                                    showAllCyclingDistances =
                                        !showAllCyclingDistances
                                "
                            >
                                {{
                                    showAllCyclingDistances
                                        ? 'Achieved only'
                                        : `Show all ${summary.cycling_total}`
                                }}
                            </button>

                            <Link
                                :href="cycling.board_href"
                                prefetch
                                class="inline-flex items-center gap-1 font-mono text-[11px] font-medium text-zinc-500 transition-colors hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                            >
                                Best Efforts Board
                                <ArrowUpRight class="size-3.5" />
                            </Link>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table
                            class="w-full text-left text-sm tabular-nums sm:table-fixed"
                        >
                            <thead
                                class="border-b border-zinc-200/70 bg-[#f7f7f5]/80 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/70 dark:bg-zinc-900/40 dark:text-zinc-400"
                            >
                                <tr>
                                    <th
                                        class="px-5 py-2.5 font-medium sm:w-[220px]"
                                    >
                                        Distance
                                    </th>
                                    <th
                                        class="px-3 py-2.5 font-medium sm:w-[170px]"
                                    >
                                        Best Time
                                    </th>
                                    <th
                                        class="px-3 py-2.5 text-right font-medium sm:w-[130px]"
                                    >
                                        Avg Speed
                                    </th>
                                    <th
                                        class="hidden px-5 py-2.5 font-medium sm:table-cell"
                                    >
                                        Activity
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-zinc-100 dark:divide-zinc-800/70"
                            >
                                <tr
                                    v-for="row in visibleCyclingRows"
                                    :key="row.key"
                                    class="transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                                >
                                    <td class="px-5 py-2.5 whitespace-nowrap">
                                        <div
                                            class="inline-flex items-center gap-1.5"
                                        >
                                            <span
                                                class="font-medium text-zinc-900 dark:text-zinc-100"
                                            >
                                                {{ row.label }}
                                            </span>
                                            <span
                                                v-if="row.is_tt"
                                                class="rounded bg-sky-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-sky-600 uppercase dark:text-sky-400"
                                            >
                                                TT
                                            </span>
                                        </div>
                                    </td>

                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <div
                                            v-if="row.best !== null"
                                            class="inline-flex items-center gap-1.5"
                                        >
                                            <Link
                                                :href="
                                                    showActivity.url(
                                                        row.best.activity_id,
                                                    )
                                                "
                                                prefetch
                                                :title="row.best.activity_name"
                                                class="font-mono text-sm font-semibold text-sky-600 underline-offset-2 transition-colors hover:text-sky-500 hover:underline dark:text-sky-400 dark:hover:text-sky-300"
                                            >
                                                {{
                                                    formatEffortTime(
                                                        row.best
                                                            .effective_seconds,
                                                    )
                                                }}
                                            </Link>

                                            <span
                                                v-if="
                                                    isSeasonView &&
                                                    row.best.is_all_time_pb
                                                "
                                                title="All-time personal best"
                                                class="rounded bg-amber-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-amber-700 uppercase dark:text-amber-400"
                                            >
                                                PR
                                            </span>

                                            <span
                                                v-if="
                                                    row.best
                                                        .override_seconds !==
                                                    null
                                                "
                                                title="Manual time override applied"
                                                class="rounded bg-zinc-100 px-1 py-0.5 font-mono text-[9px] text-zinc-500 uppercase dark:bg-zinc-800 dark:text-zinc-400"
                                            >
                                                Edited
                                            </span>
                                        </div>
                                        <span
                                            v-else
                                            class="font-mono text-xs text-zinc-300 dark:text-zinc-600"
                                        >
                                            —
                                        </span>
                                    </td>

                                    <td
                                        class="px-3 py-2.5 text-right font-mono text-xs whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                                    >
                                        <template v-if="row.best !== null">
                                            {{
                                                formatSpeed(row.best.avg_speed)
                                            }}
                                        </template>
                                        <span
                                            v-else
                                            class="text-zinc-300 dark:text-zinc-600"
                                        >
                                            —
                                        </span>
                                    </td>

                                    <td
                                        class="hidden px-5 py-2.5 sm:table-cell"
                                    >
                                        <Link
                                            v-if="row.best !== null"
                                            :href="
                                                showActivity.url(
                                                    row.best.activity_id,
                                                )
                                            "
                                            prefetch
                                            class="group flex items-baseline justify-between gap-3 text-xs"
                                        >
                                            <span
                                                class="truncate text-zinc-700 transition-colors group-hover:text-zinc-950 dark:text-zinc-300 dark:group-hover:text-white"
                                            >
                                                {{ row.best.activity_name }}
                                            </span>
                                            <span
                                                class="shrink-0 font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                                            >
                                                {{
                                                    formatDateWithYear(
                                                        row.best.achieved_at,
                                                    )
                                                }}
                                            </span>
                                        </Link>
                                        <span
                                            v-else
                                            class="font-mono text-[11px] text-zinc-300 dark:text-zinc-600"
                                        >
                                            Not recorded
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Peak Power PBs -->
                <section
                    v-if="showPowerTable"
                    class="overflow-hidden rounded-xl border border-zinc-200/90 bg-white dark:border-zinc-800/90 dark:bg-[#141417]"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 px-5 py-3.5 dark:border-zinc-800/80"
                    >
                        <div class="flex items-center gap-2">
                            <Zap class="size-4 shrink-0 text-amber-500" />
                            <h2
                                class="text-sm font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                            >
                                Peak Power
                            </h2>
                        </div>

                        <Link
                            :href="power.board_href"
                            prefetch
                            class="inline-flex items-center gap-1 font-mono text-[11px] font-medium text-zinc-500 transition-colors hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                        >
                            Power Curve
                            <ArrowUpRight class="size-3.5" />
                        </Link>
                    </div>

                    <div class="overflow-x-auto">
                        <table
                            class="w-full text-left text-sm tabular-nums sm:table-fixed"
                        >
                            <thead
                                class="border-b border-zinc-200/70 bg-[#f7f7f5]/80 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/70 dark:bg-zinc-900/40 dark:text-zinc-400"
                            >
                                <tr>
                                    <th
                                        class="px-5 py-2.5 font-medium sm:w-[220px]"
                                    >
                                        Duration
                                    </th>
                                    <th
                                        class="px-3 py-2.5 font-medium sm:w-[170px]"
                                    >
                                        Peak Power
                                    </th>
                                    <th
                                        class="px-3 py-2.5 text-right font-medium sm:w-[130px]"
                                    >
                                        W/kg
                                    </th>
                                    <th
                                        class="hidden px-5 py-2.5 font-medium sm:table-cell"
                                    >
                                        Activity
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-zinc-100 dark:divide-zinc-800/70"
                            >
                                <tr
                                    v-for="row in achievedPowerRows"
                                    :key="row.seconds"
                                    class="transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                                >
                                    <td class="px-5 py-2.5 whitespace-nowrap">
                                        <div
                                            class="inline-flex items-baseline gap-2"
                                        >
                                            <span
                                                class="font-mono text-xs font-semibold text-zinc-900 dark:text-zinc-100"
                                            >
                                                {{ row.label }}
                                            </span>
                                            <span
                                                class="text-[11px] text-zinc-400 dark:text-zinc-500"
                                            >
                                                {{ row.effort_name }}
                                            </span>
                                        </div>
                                    </td>

                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <div
                                            v-if="row.best !== null"
                                            class="inline-flex items-center gap-1.5"
                                        >
                                            <Link
                                                :href="
                                                    showActivity.url(
                                                        row.best.activity_id,
                                                    )
                                                "
                                                prefetch
                                                :title="row.best.activity_name"
                                                class="font-mono text-sm font-semibold text-sky-600 underline-offset-2 transition-colors hover:text-sky-500 hover:underline dark:text-sky-400 dark:hover:text-sky-300"
                                            >
                                                {{
                                                    formatNumber(
                                                        row.best.watts,
                                                        0,
                                                    )
                                                }}
                                                W
                                            </Link>

                                            <span
                                                v-if="
                                                    isSeasonView &&
                                                    row.best.is_all_time_pb
                                                "
                                                title="All-time personal best"
                                                class="rounded bg-amber-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold tracking-wider text-amber-700 uppercase dark:text-amber-400"
                                            >
                                                PR
                                            </span>
                                        </div>
                                    </td>

                                    <td
                                        class="px-3 py-2.5 text-right font-mono text-xs whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                                        :title="
                                            row.best?.weight_kg !== null &&
                                            row.best?.weight_kg !== undefined
                                                ? `At ${formatWeight(row.best.weight_kg)} on or before ${formatDateWithYear(row.best.achieved_at)}`
                                                : undefined
                                        "
                                    >
                                        <template
                                            v-if="
                                                row.best?.w_per_kg !== null &&
                                                row.best?.w_per_kg !== undefined
                                            "
                                        >
                                            {{
                                                formatNumber(
                                                    row.best.w_per_kg,
                                                    2,
                                                )
                                            }}
                                            W/kg
                                        </template>
                                        <span
                                            v-else
                                            class="text-zinc-300 dark:text-zinc-600"
                                        >
                                            —
                                        </span>
                                    </td>

                                    <td
                                        class="hidden px-5 py-2.5 sm:table-cell"
                                    >
                                        <Link
                                            v-if="row.best !== null"
                                            :href="
                                                showActivity.url(
                                                    row.best.activity_id,
                                                )
                                            "
                                            prefetch
                                            class="group flex items-baseline justify-between gap-3 text-xs"
                                        >
                                            <span
                                                class="truncate text-zinc-700 transition-colors group-hover:text-zinc-950 dark:text-zinc-300 dark:group-hover:text-white"
                                            >
                                                {{ row.best.activity_name }}
                                            </span>
                                            <span
                                                class="shrink-0 font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                                            >
                                                {{
                                                    formatDateWithYear(
                                                        row.best.achieved_at,
                                                    )
                                                }}
                                            </span>
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </template>
    </div>
</template>
