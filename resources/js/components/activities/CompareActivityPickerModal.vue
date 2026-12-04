<script setup lang="ts">
import {
    Activity as ActivityIcon,
    ArrowUpDown,
    Filter,
    Heart,
    Loader2,
    MapPin,
    Plus,
    RotateCcw,
    Route as RouteIcon,
    Search,
    Star,
    Trophy,
    X,
} from '@lucide/vue';
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { useBodyScrollLock } from '@/composables/useBodyScrollLock';
import { rankBadgeClass } from '@/lib/badges';
import {
    formatDateWithYear,
    formatDurationClock,
    formatNumber,
} from '@/lib/format';
import { useSports } from '@/lib/sports';
import { useUnits } from '@/lib/units';
import { candidates as compareCandidatesRoute } from '@/routes/activities/compare';
import type {
    CandidateFilterEffortOption,
    CandidateFilterOptions,
    CandidateSearchResponse,
    ComparisonActivity,
    ComparisonCandidate,
} from '@/types/comparison';

const props = defineProps<{
    open: boolean;
    selectedIds: number[];
    baseline: ComparisonActivity | null;
    filterOptions: CandidateFilterOptions;
    initialEffort?: string | null;
}>();

const emit = defineEmits<{
    close: [];
    select: [payload: { id: number; effortKey: string | null }];
}>();

const { getSportMeta, resolveActivitySportKey, sportBadgeClasses } =
    useSports();
const {
    distanceUnit,
    inputDistanceToKm,
    kmToInputDistance,
    formatDistance,
    formatElevation,
    formatRateForMode,
} = useUnits();

useBodyScrollLock(() => props.open);

const dialogRef = ref<HTMLElement | null>(null);
const searchInputRef = ref<HTMLInputElement | null>(null);
const searchText = ref<string>('');
const selectedSport = ref<string>(props.baseline?.sport_category ?? 'all');
const selectedYear = ref<number | null>(null);
const selectedEffort = ref<string>('');
const selectedSort = ref<string>('recent');
const similarDistance = ref<boolean>(false);
const prOnly = ref<boolean>(false);
const hasStreamsOnly = ref<boolean>(false);
const favoriteOnly = ref<boolean>(false);
const sameRouteOnly = ref<boolean>(false);
const indoorFilter = ref<'all' | 'outdoor' | 'indoor'>('all');
const showAdvancedRanges = ref<boolean>(false);
const minDistanceInput = ref<string | number>('');
const maxDistanceInput = ref<string | number>('');
const minHrInput = ref<string | number>('');
const maxHrInput = ref<string | number>('');

// Live sport-scoped facets refreshed from the backend response as filters change.
const availableYears = ref<number[]>([...props.filterOptions.available_years]);
const availableEfforts = ref<CandidateFilterEffortOption[]>([
    ...props.filterOptions.available_efforts,
]);
const routeRemainingCount = ref<number>(
    props.filterOptions.baseline_route_remaining_count,
);

const items = ref<ComparisonCandidate[]>([]);
const totalCount = ref<number>(0);
const currentPage = ref<number>(1);
const hasMore = ref<boolean>(false);
const loading = ref<boolean>(false);
const loadingMore = ref<boolean>(false);
const errorMessage = ref<string | null>(null);

let debounceTimer: number | null = null;
let abortController: AbortController | null = null;
let requestSeq = 0;
let suppressFilterWatch = false;
let previouslyFocusedElement: HTMLElement | null = null;

const MAX_DISTANCE_KM = 1000;

const maxDistanceUserUnit = computed<number>(() =>
    Math.floor(kmToInputDistance(MAX_DISTANCE_KM)),
);

const canUseSimilarDistance = computed<boolean>(
    () => props.baseline !== null && props.baseline.distance_meters > 0,
);

const canUseSameRoute = computed<boolean>(
    () =>
        props.filterOptions.baseline_route_cluster_id !== null &&
        routeRemainingCount.value > 0,
);

const baselineSharesSelectedEffort = computed<boolean>(
    () =>
        selectedEffort.value !== '' &&
        props.filterOptions.baseline_effort_keys.includes(selectedEffort.value),
);

const selectedEffortLabel = computed<string>(
    () =>
        availableEfforts.value.find((e) => e.key === selectedEffort.value)
            ?.label ?? selectedEffort.value.toUpperCase(),
);

const closestRateSortLabel = computed<string>(() => {
    if (selectedSport.value === 'all') {
        return 'Closest Avg Pace / Speed';
    }

    const mode = getSportMeta(selectedSport.value).metric_mode;

    if (mode === 'pace' || mode === 'pace_100m') {
        return 'Closest Avg Pace';
    }

    if (mode === 'speed') {
        return 'Closest Avg Speed';
    }

    return 'Closest Avg Pace / Speed';
});

const sortOptions = computed<Array<{ value: string; label: string }>>(() => {
    const opts: Array<{ value: string; label: string }> = [
        { value: 'recent', label: 'Most Recent' },
    ];

    if (selectedEffort.value !== '') {
        opts.push(
            {
                value: 'effort_fastest',
                label: `Fastest ${selectedEffortLabel.value}`,
            },
            {
                value: 'effort_hr_asc',
                label: `Lowest ${selectedEffortLabel.value} HR`,
            },
        );
    }

    opts.push(
        { value: 'fastest', label: 'Fastest Avg Pace / Speed' },
        { value: 'hr_asc', label: 'Lowest Avg HR' },
        { value: 'hr_desc', label: 'Highest Avg HR' },
        { value: 'distance_desc', label: 'Longest Distance' },
        { value: 'distance_asc', label: 'Shortest Distance' },
    );

    if (canUseSimilarDistance.value) {
        opts.push({ value: 'closest_distance', label: 'Closest Distance' });
    }

    if (
        props.baseline !== null &&
        props.baseline.avg_speed !== null &&
        props.baseline.avg_speed > 0
    ) {
        opts.push({
            value: 'closest_pace',
            label: closestRateSortLabel.value,
        });
    }

    return opts;
});

function normalizeInputString(raw: string | number | null | undefined): string {
    if (raw === null || raw === undefined) {
        return '';
    }

    return String(raw).trim();
}

function parseDistanceToMeters(raw: string | number): {
    value: number | null;
    error: string | null;
} {
    const trimmed = normalizeInputString(raw);

    if (trimmed === '') {
        return { value: null, error: null };
    }

    const parsed = Number(trimmed);

    if (!Number.isFinite(parsed) || parsed < 0) {
        return { value: null, error: 'Distance must be 0 or greater.' };
    }

    const meters = Math.round(inputDistanceToKm(parsed) * 1000);

    if (meters > MAX_DISTANCE_KM * 1000) {
        return {
            value: null,
            error: `Distance must be at most ${formatNumber(maxDistanceUserUnit.value, 0)} ${distanceUnit.value}.`,
        };
    }

    return { value: meters, error: null };
}

function parseHrInput(raw: string | number): {
    value: number | null;
    error: string | null;
} {
    const trimmed = normalizeInputString(raw);

    if (trimmed === '') {
        return { value: null, error: null };
    }

    const parsed = Number(trimmed);

    if (!Number.isFinite(parsed) || parsed < 30 || parsed > 250) {
        return {
            value: null,
            error: 'Heart rate must be between 30 and 250 bpm.',
        };
    }

    return { value: Math.round(parsed), error: null };
}

const rangeValidationError = computed<string | null>(() => {
    if (!similarDistance.value) {
        const minD = parseDistanceToMeters(minDistanceInput.value);
        const maxD = parseDistanceToMeters(maxDistanceInput.value);

        if (minD.error) {
            return minD.error;
        }

        if (maxD.error) {
            return maxD.error;
        }

        if (
            minD.value !== null &&
            maxD.value !== null &&
            maxD.value < minD.value
        ) {
            return 'Max distance must be greater than or equal to min distance.';
        }
    }

    const minH = parseHrInput(minHrInput.value);
    const maxH = parseHrInput(maxHrInput.value);

    if (minH.error) {
        return minH.error;
    }

    if (maxH.error) {
        return maxH.error;
    }

    if (minH.value !== null && maxH.value !== null && maxH.value < minH.value) {
        return 'Max HR must be greater than or equal to min HR.';
    }

    return null;
});

const hasActiveFilters = computed<boolean>(
    () =>
        searchText.value.trim() !== '' ||
        selectedSport.value !== (props.baseline?.sport_category ?? 'all') ||
        selectedYear.value !== null ||
        selectedEffort.value !== '' ||
        selectedSort.value !== 'recent' ||
        similarDistance.value ||
        prOnly.value ||
        hasStreamsOnly.value ||
        favoriteOnly.value ||
        sameRouteOnly.value ||
        indoorFilter.value !== 'all' ||
        normalizeInputString(minDistanceInput.value) !== '' ||
        normalizeInputString(maxDistanceInput.value) !== '' ||
        normalizeInputString(minHrInput.value) !== '' ||
        normalizeInputString(maxHrInput.value) !== '',
);

function clearPendingDebounce(): void {
    if (debounceTimer !== null) {
        window.clearTimeout(debounceTimer);
        debounceTimer = null;
    }
}

function ensureValidSort(): void {
    if (!sortOptions.value.some((opt) => opt.value === selectedSort.value)) {
        selectedSort.value = 'recent';
    }
}

function buildQueryParams(page: number): Record<string, string | number> {
    const query: Record<string, string | number> = {
        page,
        per_page: 25,
        sort: selectedSort.value,
    };

    if (props.selectedIds.length > 0) {
        query.exclude_ids = props.selectedIds.join(',');
    }

    if (props.baseline !== null) {
        query.baseline_id = props.baseline.id;
    }

    const trimmedSearch = searchText.value.trim();

    if (trimmedSearch !== '') {
        query.search = trimmedSearch;
    }

    if (selectedSport.value !== '') {
        query.sport = selectedSport.value;
    }

    if (selectedYear.value !== null) {
        query.year = selectedYear.value;
    }

    if (selectedEffort.value !== '') {
        query.effort = selectedEffort.value;
    }

    if (similarDistance.value && canUseSimilarDistance.value) {
        query.similar_distance = 1;
    } else {
        const minDist = parseDistanceToMeters(minDistanceInput.value).value;
        const maxDist = parseDistanceToMeters(maxDistanceInput.value).value;

        if (minDist !== null) {
            query.min_distance_m = minDist;
        }

        if (maxDist !== null) {
            query.max_distance_m = maxDist;
        }
    }

    const minHr = parseHrInput(minHrInput.value).value;
    const maxHr = parseHrInput(maxHrInput.value).value;

    if (minHr !== null) {
        query.min_hr = minHr;
    }

    if (maxHr !== null) {
        query.max_hr = maxHr;
    }

    if (prOnly.value) {
        query.pr_only = 1;
    }

    if (hasStreamsOnly.value) {
        query.has_streams = 1;
    }

    if (favoriteOnly.value) {
        query.favorite = 1;
    }

    if (sameRouteOnly.value && canUseSameRoute.value) {
        query.same_route = 1;
    }

    if (indoorFilter.value !== 'all') {
        query.indoor = indoorFilter.value;
    }

    return query;
}

async function fetchCandidates(page = 1, append = false): Promise<void> {
    if (!props.open) {
        return;
    }

    clearPendingDebounce();

    if (rangeValidationError.value !== null) {
        if (abortController !== null) {
            abortController.abort();
            abortController = null;
        }

        requestSeq++;
        loading.value = false;
        loadingMore.value = false;
        errorMessage.value = null;

        return;
    }

    if (append && loading.value) {
        return;
    }

    if (abortController !== null) {
        abortController.abort();
    }

    const controller = new AbortController();
    abortController = controller;
    const mySeq = ++requestSeq;
    errorMessage.value = null;

    if (append) {
        loadingMore.value = true;
    } else {
        loading.value = true;
    }

    try {
        const url = compareCandidatesRoute.url({
            query: buildQueryParams(page),
        });
        const response = await fetch(url, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        });

        if (mySeq !== requestSeq) {
            return;
        }

        if (!response.ok) {
            throw new Error(`Request failed (${response.status})`);
        }

        const payload = (await response.json()) as CandidateSearchResponse;

        if (mySeq !== requestSeq) {
            return;
        }

        items.value = append ? [...items.value, ...payload.data] : payload.data;
        totalCount.value = payload.meta.total;
        currentPage.value = payload.meta.current_page;
        hasMore.value = payload.meta.has_more;

        if (payload.facets) {
            availableYears.value = payload.facets.available_years;
            availableEfforts.value = payload.facets.available_efforts;
            routeRemainingCount.value =
                payload.facets.baseline_route_remaining_count;
        }
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }

        if (mySeq !== requestSeq) {
            return;
        }

        errorMessage.value =
            'Could not load activities. Check your filters and try again.';
    } finally {
        if (mySeq === requestSeq) {
            loading.value = false;
            loadingMore.value = false;
        }
    }
}

function scheduleFetch(): void {
    if (!props.open || suppressFilterWatch) {
        return;
    }

    clearPendingDebounce();
    debounceTimer = window.setTimeout(() => {
        if (!props.open) {
            return;
        }

        void fetchCandidates(1, false);
    }, 180);
}

function resetFilters(): void {
    clearPendingDebounce();
    suppressFilterWatch = true;

    searchText.value = '';
    selectedSport.value = props.baseline?.sport_category ?? 'all';
    selectedYear.value = null;
    selectedEffort.value = '';
    selectedSort.value = 'recent';
    similarDistance.value = false;
    prOnly.value = false;
    hasStreamsOnly.value = false;
    favoriteOnly.value = false;
    sameRouteOnly.value = false;
    indoorFilter.value = 'all';
    minDistanceInput.value = '';
    maxDistanceInput.value = '';
    minHrInput.value = '';
    maxHrInput.value = '';
    errorMessage.value = null;

    void nextTick(() => {
        suppressFilterWatch = false;
        void fetchCandidates(1, false);
    });
}

function handleSportChange(nextSport: string): void {
    suppressFilterWatch = true;
    selectedSport.value = nextSport;
    selectedEffort.value = '';
    selectedYear.value = null;

    if (
        selectedSort.value === 'effort_fastest' ||
        selectedSort.value === 'effort_hr_asc'
    ) {
        selectedSort.value = 'recent';
    }

    void nextTick(() => {
        suppressFilterWatch = false;
        void fetchCandidates(1, false);
    });
}

function handleEffortChange(nextEffort: string): void {
    selectedEffort.value = nextEffort;

    if (nextEffort !== '') {
        if (
            selectedSort.value === 'recent' ||
            selectedSort.value === 'fastest'
        ) {
            selectedSort.value = 'effort_fastest';
        }
    } else if (
        selectedSort.value === 'effort_fastest' ||
        selectedSort.value === 'effort_hr_asc'
    ) {
        selectedSort.value = 'recent';
    }
}

function selectCandidate(candidate: ComparisonCandidate): void {
    if (loading.value) {
        return;
    }

    emit('select', {
        id: candidate.id,
        effortKey:
            selectedEffort.value !== '' &&
            candidate.matched_effort !== null &&
            baselineSharesSelectedEffort.value
                ? selectedEffort.value
                : null,
    });
}

function sportMetaFor(candidate: ComparisonCandidate) {
    const key = resolveActivitySportKey(
        candidate.sport_category,
        candidate.effective_discipline,
        candidate.is_indoor,
    );

    return getSportMeta(key);
}

function formatCandidatePaceOrSpeed(candidate: ComparisonCandidate): string {
    return formatRateForMode(
        candidate.avg_speed,
        sportMetaFor(candidate).metric_mode,
    );
}

function formatCandidateDate(dateStr: string): string {
    return formatDateWithYear(dateStr);
}

let keydownListenerAttached = false;

function getFocusableElements(): HTMLElement[] {
    if (!dialogRef.value) {
        return [];
    }

    const selectors = [
        'a[href]',
        'button:not([disabled])',
        'input:not([disabled])',
        'select:not([disabled])',
        'textarea:not([disabled])',
        '[tabindex]:not([tabindex="-1"]):not([disabled])',
    ].join(',');

    return Array.from(
        dialogRef.value.querySelectorAll<HTMLElement>(selectors),
    ).filter((el) => el.getClientRects().length > 0);
}

function handleKeydown(event: KeyboardEvent): void {
    if (!props.open) {
        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('close');

        return;
    }

    if (event.key === 'Tab') {
        const focusables = getFocusableElements();

        if (focusables.length === 0) {
            event.preventDefault();

            return;
        }

        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        const active = document.activeElement as HTMLElement | null;

        if (event.shiftKey) {
            if (active === first || !dialogRef.value?.contains(active)) {
                event.preventDefault();
                last.focus();
            }
        } else if (active === last || !dialogRef.value?.contains(active)) {
            event.preventDefault();
            first.focus();
        }
    }
}

function attachKeydownListener(): void {
    if (keydownListenerAttached || typeof document === 'undefined') {
        return;
    }

    document.addEventListener('keydown', handleKeydown);
    keydownListenerAttached = true;
}

function detachKeydownListener(): void {
    if (!keydownListenerAttached || typeof document === 'undefined') {
        return;
    }

    document.removeEventListener('keydown', handleKeydown);
    keydownListenerAttached = false;
}

watch(
    () => props.filterOptions,
    (next) => {
        availableYears.value = [...next.available_years];
        availableEfforts.value = [...next.available_efforts];
        routeRemainingCount.value = next.baseline_route_remaining_count;
    },
    { deep: true },
);

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            attachKeydownListener();
        } else {
            detachKeydownListener();
        }
    },
    { immediate: true },
);

watch(
    () => props.open,
    async (isOpen) => {
        if (!isOpen) {
            clearPendingDebounce();

            if (abortController !== null) {
                abortController.abort();
                abortController = null;
            }

            requestSeq++;
            loading.value = false;
            loadingMore.value = false;

            const toRestore = previouslyFocusedElement;
            previouslyFocusedElement = null;

            if (toRestore && typeof toRestore.focus === 'function') {
                await nextTick();

                if (toRestore.isConnected) {
                    toRestore.focus();
                }
            }

            return;
        }

        previouslyFocusedElement =
            document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;

        suppressFilterWatch = true;
        availableYears.value = [...props.filterOptions.available_years];
        availableEfforts.value = [...props.filterOptions.available_efforts];
        routeRemainingCount.value =
            props.filterOptions.baseline_route_remaining_count;

        searchText.value = '';
        selectedSport.value = props.baseline?.sport_category ?? 'all';
        selectedYear.value = null;
        selectedSort.value = 'recent';
        similarDistance.value = false;
        prOnly.value = false;
        hasStreamsOnly.value = false;
        favoriteOnly.value = false;
        sameRouteOnly.value = false;
        indoorFilter.value = 'all';
        minDistanceInput.value = '';
        maxDistanceInput.value = '';
        minHrInput.value = '';
        maxHrInput.value = '';
        showAdvancedRanges.value = false;
        handleEffortChange(props.initialEffort ?? '');
        ensureValidSort();
        errorMessage.value = null;

        await nextTick();
        suppressFilterWatch = false;
        searchInputRef.value?.focus();
        void fetchCandidates(1, false);
    },
);

watch(
    [
        selectedYear,
        selectedEffort,
        selectedSort,
        similarDistance,
        prOnly,
        hasStreamsOnly,
        favoriteOnly,
        sameRouteOnly,
        indoorFilter,
    ],
    () => {
        if (props.open && !suppressFilterWatch) {
            void fetchCandidates(1, false);
        }
    },
);

watch(
    [searchText, minDistanceInput, maxDistanceInput, minHrInput, maxHrInput],
    () => {
        scheduleFetch();
    },
);

onUnmounted(() => {
    detachKeydownListener();
    clearPendingDebounce();

    if (abortController !== null) {
        abortController.abort();
        abortController = null;
    }
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open"
            class="fixed inset-0 z-50 flex items-start justify-center bg-zinc-950/60 p-3 backdrop-blur-xs sm:items-center sm:p-6"
            role="dialog"
            aria-modal="true"
            aria-labelledby="compare-activity-picker-title"
            @click.self="emit('close')"
        >
            <div
                ref="dialogRef"
                class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-2xl dark:border-zinc-800 dark:bg-[#141417]"
            >
                <!-- Header -->
                <div
                    class="flex items-center justify-between gap-3 border-b border-zinc-200/80 px-5 py-4 dark:border-zinc-800/80"
                >
                    <div>
                        <h2
                            id="compare-activity-picker-title"
                            class="text-base font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            Find Any Activity to Compare
                        </h2>
                        <p
                            class="mt-0.5 font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                        >
                            Search your entire archive by best-effort distance,
                            year, pace, heart rate, or route.
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label="Close activity picker"
                        class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg border border-zinc-200 text-zinc-500 transition-colors hover:border-zinc-300 hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500 dark:border-zinc-800 dark:text-zinc-400 dark:hover:border-zinc-700 dark:hover:text-zinc-100"
                        @click="emit('close')"
                    >
                        <X class="size-4" />
                    </button>
                </div>

                <!-- Search & Primary Controls -->
                <div
                    class="space-y-3 border-b border-zinc-200/80 bg-zinc-50/70 px-5 py-3.5 dark:border-zinc-800/80 dark:bg-zinc-900/40"
                >
                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-12">
                        <!-- Search -->
                        <div class="relative sm:col-span-5">
                            <Search
                                class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-zinc-400"
                            />
                            <input
                                ref="searchInputRef"
                                v-model="searchText"
                                type="search"
                                aria-label="Search activities"
                                placeholder="Name, location, or year (e.g. 2021)..."
                                class="h-9 w-full rounded-lg border border-zinc-200 bg-white pr-3 pl-8 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-700/90 dark:bg-zinc-950 dark:text-zinc-100"
                            />
                        </div>

                        <!-- Best Effort Distance Filter -->
                        <div class="relative sm:col-span-3">
                            <Trophy
                                class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-amber-500"
                            />
                            <select
                                :value="selectedEffort"
                                :disabled="availableEfforts.length === 0"
                                aria-label="Filter by best effort distance"
                                class="h-9 w-full cursor-pointer rounded-lg border border-zinc-200 bg-white pr-2 pl-8 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 disabled:cursor-not-allowed disabled:opacity-50 dark:border-zinc-700/90 dark:bg-zinc-950 dark:text-zinc-100"
                                @change="
                                    handleEffortChange(
                                        ($event.target as HTMLSelectElement)
                                            .value,
                                    )
                                "
                            >
                                <option value="">
                                    {{
                                        availableEfforts.length === 0
                                            ? 'No Best Efforts'
                                            : 'Any Best Effort'
                                    }}
                                </option>
                                <option
                                    v-for="eff in availableEfforts"
                                    :key="eff.key"
                                    :value="eff.key"
                                >
                                    {{ eff.label }} ({{
                                        formatNumber(eff.count, 0)
                                    }})
                                </option>
                            </select>
                        </div>

                        <!-- Sort -->
                        <div class="relative sm:col-span-4">
                            <ArrowUpDown
                                class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-zinc-400"
                            />
                            <select
                                v-model="selectedSort"
                                aria-label="Sort activities"
                                class="h-9 w-full cursor-pointer rounded-lg border border-zinc-200 bg-white pr-2 pl-8 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-700/90 dark:bg-zinc-950 dark:text-zinc-100"
                            >
                                <option
                                    v-for="opt in sortOptions"
                                    :key="opt.value"
                                    :value="opt.value"
                                >
                                    {{ opt.label }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <!-- Year Pills -->
                    <div
                        v-if="availableYears.length > 1"
                        role="group"
                        aria-label="Filter by year"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <span
                            class="mr-1 font-mono text-[10px] tracking-wider text-zinc-400 uppercase dark:text-zinc-500"
                        >
                            Year
                        </span>
                        <button
                            type="button"
                            :aria-pressed="selectedYear === null"
                            class="cursor-pointer rounded-md border px-2 py-0.5 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                selectedYear === null
                                    ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-950'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="selectedYear = null"
                        >
                            All
                        </button>
                        <button
                            v-for="yr in availableYears"
                            :key="yr"
                            type="button"
                            :aria-pressed="selectedYear === yr"
                            class="cursor-pointer rounded-md border px-2 py-0.5 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                selectedYear === yr
                                    ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-950'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="
                                selectedYear = selectedYear === yr ? null : yr
                            "
                        >
                            {{ yr }}
                        </button>
                    </div>

                    <!-- Quick Toggle Chips + Sport Selector -->
                    <div class="flex flex-wrap items-center gap-1.5">
                        <select
                            :value="selectedSport"
                            aria-label="Filter by sport"
                            class="h-7 cursor-pointer rounded-md border border-zinc-200 bg-white px-2 font-mono text-[11px] text-zinc-700 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300"
                            @change="
                                handleSportChange(
                                    ($event.target as HTMLSelectElement).value,
                                )
                            "
                        >
                            <option value="all">All Sports</option>
                            <option
                                v-for="sp in filterOptions.available_sports"
                                :key="sp.key"
                                :value="sp.key"
                            >
                                {{ sp.label }} ({{ formatNumber(sp.count, 0) }})
                            </option>
                        </select>

                        <button
                            v-if="canUseSimilarDistance"
                            type="button"
                            :aria-pressed="similarDistance"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                similarDistance
                                    ? 'border-emerald-500/40 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="similarDistance = !similarDistance"
                        >
                            Similar distance (±15%)
                        </button>

                        <button
                            type="button"
                            :aria-pressed="prOnly"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                prOnly
                                    ? 'border-amber-500/40 bg-amber-500/12 text-amber-700 dark:text-amber-300'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="prOnly = !prOnly"
                        >
                            <Trophy class="size-3" />
                            {{
                                selectedEffort !== ''
                                    ? `Top 10 ${selectedEffortLabel}`
                                    : 'PRs / Top 3'
                            }}
                        </button>

                        <button
                            v-if="canUseSameRoute"
                            type="button"
                            :aria-pressed="sameRouteOnly"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                sameRouteOnly
                                    ? 'border-sky-500/40 bg-sky-500/12 text-sky-700 dark:text-sky-300'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="sameRouteOnly = !sameRouteOnly"
                        >
                            <RouteIcon class="size-3" />
                            Same Route ({{
                                formatNumber(routeRemainingCount, 0)
                            }})
                        </button>

                        <button
                            type="button"
                            :aria-pressed="hasStreamsOnly"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                hasStreamsOnly
                                    ? 'border-emerald-500/40 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="hasStreamsOnly = !hasStreamsOnly"
                        >
                            <ActivityIcon class="size-3" />
                            Has Streams
                        </button>

                        <button
                            type="button"
                            :aria-pressed="favoriteOnly"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                favoriteOnly
                                    ? 'border-amber-500/40 bg-amber-500/12 text-amber-700 dark:text-amber-300'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="favoriteOnly = !favoriteOnly"
                        >
                            <Star class="size-3" />
                            Favorites
                        </button>

                        <button
                            type="button"
                            :aria-expanded="showAdvancedRanges"
                            class="inline-flex h-7 cursor-pointer items-center gap-1 rounded-md border px-2 font-mono text-[11px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
                            :class="
                                showAdvancedRanges
                                    ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-950'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400'
                            "
                            @click="showAdvancedRanges = !showAdvancedRanges"
                        >
                            <Filter class="size-3" />
                            Distance / HR
                        </button>

                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            class="ml-auto inline-flex h-7 cursor-pointer items-center gap-1 rounded-md px-2 font-mono text-[11px] text-zinc-500 transition-colors hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500 dark:text-zinc-400 dark:hover:text-zinc-100"
                            @click="resetFilters"
                        >
                            <RotateCcw class="size-3" />
                            Reset
                        </button>
                    </div>

                    <!-- Optional Range Inputs -->
                    <div
                        v-if="showAdvancedRanges"
                        class="space-y-1.5 border-t border-zinc-200/70 pt-2.5 dark:border-zinc-800/70"
                    >
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                            <label class="flex flex-col gap-1">
                                <span
                                    class="font-mono text-[10px] text-zinc-500 uppercase"
                                >
                                    Min ({{ distanceUnit }})
                                </span>
                                <input
                                    v-model="minDistanceInput"
                                    type="number"
                                    step="0.5"
                                    min="0"
                                    :max="maxDistanceUserUnit"
                                    :disabled="similarDistance"
                                    placeholder="e.g. 4.5"
                                    class="h-8 rounded-md border border-zinc-200 bg-white px-2 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-100"
                                />
                            </label>
                            <label class="flex flex-col gap-1">
                                <span
                                    class="font-mono text-[10px] text-zinc-500 uppercase"
                                >
                                    Max ({{ distanceUnit }})
                                </span>
                                <input
                                    v-model="maxDistanceInput"
                                    type="number"
                                    step="0.5"
                                    min="0"
                                    :max="maxDistanceUserUnit"
                                    :disabled="similarDistance"
                                    placeholder="e.g. 7.0"
                                    class="h-8 rounded-md border border-zinc-200 bg-white px-2 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-100"
                                />
                            </label>
                            <label class="flex flex-col gap-1">
                                <span
                                    class="font-mono text-[10px] text-zinc-500 uppercase"
                                >
                                    Min Activity HR
                                </span>
                                <input
                                    v-model="minHrInput"
                                    type="number"
                                    min="30"
                                    max="250"
                                    placeholder="e.g. 140"
                                    class="h-8 rounded-md border border-zinc-200 bg-white px-2 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-100"
                                />
                            </label>
                            <label class="flex flex-col gap-1">
                                <span
                                    class="font-mono text-[10px] text-zinc-500 uppercase"
                                >
                                    Max Activity HR
                                </span>
                                <input
                                    v-model="maxHrInput"
                                    type="number"
                                    min="30"
                                    max="250"
                                    placeholder="e.g. 165"
                                    class="h-8 rounded-md border border-zinc-200 bg-white px-2 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-100"
                                />
                            </label>
                            <label class="flex flex-col gap-1">
                                <span
                                    class="font-mono text-[10px] text-zinc-500 uppercase"
                                >
                                    Environment
                                </span>
                                <select
                                    v-model="indoorFilter"
                                    class="h-8 cursor-pointer rounded-md border border-zinc-200 bg-white px-2 font-mono text-xs text-zinc-900 focus:border-emerald-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/30 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-100"
                                >
                                    <option value="all">All</option>
                                    <option value="outdoor">Outdoor</option>
                                    <option value="indoor">Indoor</option>
                                </select>
                            </label>
                        </div>
                    </div>
                    <p
                        v-if="rangeValidationError"
                        role="alert"
                        class="font-mono text-[11px] text-rose-600 dark:text-rose-400"
                    >
                        {{ rangeValidationError }}
                    </p>
                </div>

                <!-- Results Status Bar -->
                <div
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-100 px-5 py-2 font-mono text-[11px] text-zinc-500 dark:border-zinc-800/80 dark:text-zinc-400"
                >
                    <span
                        v-if="loading"
                        class="inline-flex items-center gap-1.5"
                    >
                        <Loader2 class="size-3 animate-spin" />
                        Searching activities...
                    </span>
                    <span v-else>
                        Showing {{ formatNumber(items.length, 0) }} of
                        {{ formatNumber(totalCount, 0) }} matching
                        {{ totalCount === 1 ? 'activity' : 'activities' }}
                    </span>
                    <span
                        v-if="baselineSharesSelectedEffort"
                        class="text-amber-600 dark:text-amber-400"
                    >
                        Opens aligned on {{ selectedEffortLabel }} window
                    </span>
                    <span
                        v-else-if="selectedEffort !== ''"
                        class="text-zinc-400 dark:text-zinc-500"
                    >
                        Filtered to activities with a
                        {{ selectedEffortLabel }} effort
                    </span>
                </div>

                <!-- Scrollable Results -->
                <div
                    class="min-h-0 flex-1 divide-y divide-zinc-100 overflow-y-auto transition-opacity dark:divide-zinc-800/80"
                    :class="
                        loading && items.length > 0
                            ? 'pointer-events-none opacity-60'
                            : ''
                    "
                >
                    <div
                        v-if="loading && items.length === 0"
                        class="flex items-center justify-center gap-2 py-16 font-mono text-xs text-zinc-400"
                    >
                        <Loader2 class="size-4 animate-spin" />
                        Loading activities...
                    </div>

                    <div
                        v-else-if="errorMessage"
                        class="px-5 py-12 text-center font-mono text-xs text-rose-600 dark:text-rose-400"
                    >
                        {{ errorMessage }}
                    </div>

                    <div
                        v-else-if="items.length === 0"
                        class="px-5 py-14 text-center"
                    >
                        <p
                            class="font-mono text-xs text-zinc-500 dark:text-zinc-400"
                        >
                            No activities match those filters.
                        </p>
                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            class="mt-3 cursor-pointer rounded-lg border border-zinc-200 px-3 py-1.5 font-mono text-xs text-zinc-700 hover:border-zinc-300 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500 dark:border-zinc-700 dark:text-zinc-300"
                            @click="resetFilters"
                        >
                            Reset all filters
                        </button>
                    </div>

                    <button
                        v-for="candidate in items"
                        v-else
                        :key="candidate.id"
                        type="button"
                        :disabled="loading"
                        class="flex w-full cursor-pointer items-center justify-between gap-4 px-5 py-3 text-left transition-colors hover:bg-emerald-500/[0.04] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-zinc-500 disabled:cursor-wait dark:hover:bg-emerald-500/[0.06]"
                        @click="selectCandidate(candidate)"
                    >
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span
                                    class="truncate text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                                >
                                    {{ candidate.name }}
                                </span>
                                <span
                                    :class="[
                                        'rounded border px-1.5 py-0.5 font-mono text-[9px]',
                                        sportBadgeClasses(
                                            sportMetaFor(candidate).color_token,
                                        ),
                                    ]"
                                >
                                    {{ sportMetaFor(candidate).short_label }}
                                </span>
                                <span
                                    v-if="candidate.same_route"
                                    class="rounded border border-sky-500/30 bg-sky-500/10 px-1.5 py-0.5 font-mono text-[9px] text-sky-700 dark:text-sky-300"
                                >
                                    Same Route
                                </span>
                                <span
                                    v-if="candidate.matched_effort"
                                    class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 font-mono text-[10px] font-semibold"
                                    :class="
                                        candidate.matched_effort.rank !==
                                            null &&
                                        candidate.matched_effort.rank >= 1 &&
                                        candidate.matched_effort.rank <= 3
                                            ? rankBadgeClass(
                                                  candidate.matched_effort.rank,
                                              )
                                            : 'border-amber-500/35 bg-amber-500/12 text-amber-800 dark:text-amber-300'
                                    "
                                >
                                    <Trophy class="size-2.5" />
                                    {{ candidate.matched_effort.label }}
                                    <template
                                        v-if="
                                            candidate.matched_effort.rank !==
                                                null &&
                                            candidate.matched_effort.rank <= 10
                                        "
                                    >
                                        #{{ candidate.matched_effort.rank }}
                                    </template>
                                    ·
                                    {{
                                        formatDurationClock(
                                            candidate.matched_effort
                                                .effective_seconds,
                                        )
                                    }}
                                    <template
                                        v-if="
                                            candidate.matched_effort.avg_hr !==
                                            null
                                        "
                                    >
                                        ·
                                        {{ candidate.matched_effort.avg_hr }}
                                        bpm
                                    </template>
                                </span>
                            </div>

                            <div
                                class="mt-1 flex flex-wrap items-center gap-x-2.5 gap-y-0.5 font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                            >
                                <span>{{
                                    formatCandidateDate(
                                        candidate.started_at_local,
                                    )
                                }}</span>
                                <span
                                    v-if="candidate.location_name"
                                    class="inline-flex items-center gap-0.5 text-zinc-400 dark:text-zinc-500"
                                >
                                    <MapPin class="size-2.5" />
                                    {{ candidate.location_name }}
                                </span>
                                <span>·</span>
                                <span
                                    class="font-medium text-zinc-700 dark:text-zinc-300"
                                >
                                    {{
                                        formatDistance(
                                            candidate.distance_meters,
                                            2,
                                        )
                                    }}
                                </span>
                                <span>·</span>
                                <span>{{
                                    formatDurationClock(
                                        candidate.duration_seconds,
                                    )
                                }}</span>
                                <template v-if="candidate.avg_speed !== null">
                                    <span>·</span>
                                    <span
                                        class="text-emerald-700 dark:text-emerald-400"
                                    >
                                        {{
                                            formatCandidatePaceOrSpeed(
                                                candidate,
                                            )
                                        }}
                                    </span>
                                </template>
                                <template v-if="candidate.avg_hr !== null">
                                    <span>·</span>
                                    <span
                                        class="inline-flex items-center gap-0.5 text-rose-600 dark:text-rose-400"
                                    >
                                        <Heart class="size-2.5" />
                                        {{ candidate.avg_hr }} bpm
                                    </span>
                                </template>
                                <template
                                    v-if="
                                        candidate.elevation_gain !== null &&
                                        candidate.elevation_gain >= 5
                                    "
                                >
                                    <span>·</span>
                                    <span>
                                        +{{
                                            formatElevation(
                                                candidate.elevation_gain,
                                            )
                                        }}
                                    </span>
                                </template>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <span
                                v-if="candidate.has_streams"
                                class="rounded border border-emerald-500/25 bg-emerald-500/10 px-1.5 py-0.5 font-mono text-[9px] text-emerald-700 dark:text-emerald-300"
                            >
                                Streams
                            </span>
                            <span
                                class="inline-flex size-7 items-center justify-center rounded-lg border border-zinc-200 text-zinc-500 dark:border-zinc-700 dark:text-zinc-400"
                            >
                                <Plus class="size-3.5" />
                            </span>
                        </div>
                    </button>

                    <!-- Load More -->
                    <div v-if="hasMore" class="p-3 text-center">
                        <button
                            type="button"
                            :disabled="loading || loadingMore"
                            class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-4 py-1.5 font-mono text-xs text-zinc-700 transition-colors hover:border-zinc-300 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300"
                            @click="fetchCandidates(currentPage + 1, true)"
                        >
                            <Loader2
                                v-if="loadingMore"
                                class="size-3.5 animate-spin"
                            />
                            {{
                                loadingMore
                                    ? 'Loading...'
                                    : `Load more (${formatNumber(totalCount - items.length, 0)} remaining)`
                            }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
