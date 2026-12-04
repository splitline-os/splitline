<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    BatteryCharging,
    Bike,
    Compass,
    Dumbbell,
    Flame,
    Footprints,
    HeartPulse,
    LayoutGrid,
    ListFilter,
    Map,
    Menu,
    Moon,
    Mountain,
    MountainSnow,
    Navigation,
    Route,
    Sparkles,
    Sun,
    Target,
    Timer,
    TrendingUp,
    Trophy,
    Waves,
    // Wrench,
    Zap,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import SplitlineMark from '@/components/SplitlineMark.vue';
import StudioSidebarContent, {
    type StudioNavGroup,
    type StudioNavItem,
} from '@/components/StudioSidebarContent.vue';
import { Toaster } from '@/components/ui/sonner';
import { useAppearance } from '@/composables/useAppearance';
import { useBodyScrollLock } from '@/composables/useBodyScrollLock';
import { formatRelativeTime } from '@/lib/format';
import { useSports } from '@/lib/sports';
import { dashboard } from '@/routes';
import { index as activitiesIndex } from '@/routes/activities';
import { index as fitnessIndex } from '@/routes/fitness';
// import { index as gearIndex } from '@/routes/gear';
import { index as goalsIndex } from '@/routes/goals';
import { index as heatmapIndex } from '@/routes/heatmap';
import { index as insightsIndex } from '@/routes/insights';
import { index as recapIndex } from '@/routes/recap';
import { index as routesIndex } from '@/routes/routes';
import { index as segmentsIndex } from '@/routes/segments';
import { index as settingsIndex } from '@/routes/settings';
import { status as syncStatus, store as syncStore } from '@/routes/sync';
import { useEnrichmentQueueFeed } from '@/composables/useEnrichmentQueueFeed';
import type { EnrichmentQueueJobs } from '@/types/global';

const SPORT_ICON_MAP: Record<string, Component> = {
    footprints: Footprints,
    bike: Bike,
    mountain: Mountain,
    'mountain-snow': MountainSnow,
    compass: Compass,
    timer: Timer,
    activity: Activity,
    zap: Zap,
    'battery-charging': BatteryCharging,
    navigation: Navigation,
    waves: Waves,
    dumbbell: Dumbbell,
    flame: Flame,
    'heart-pulse': HeartPulse,
};

function resolveSportIcon(iconName: string | null | undefined): Component {
    if (!iconName) {
        return Activity;
    }

    return SPORT_ICON_MAP[iconName.toLowerCase()] ?? Activity;
}

const page = usePage();
const { resolvedAppearance, updateAppearance } = useAppearance();
const { nav: sportsNav, pinSubDisciplines } = useSports();

const appName = computed<string>(() => page.props.name || 'Splitline');
const appVersion = computed<string>(() => page.props.appVersion);

const dashboardHref = dashboard.url();
const settingsHref = settingsIndex.url();

const navGroups = computed<StudioNavGroup[]>(() => {
    const groups: StudioNavGroup[] = [
        {
            title: 'Overview',
            items: [
                {
                    key: 'dashboard',
                    label: 'Health Overview',
                    href: dashboardHref,
                    icon: LayoutGrid,
                    exact: true,
                    activePrefixes: ['/health/'],
                },
                {
                    key: 'fitness',
                    label: 'Training Load',
                    href: fitnessIndex.url(),
                    icon: TrendingUp,
                },
                {
                    key: 'insights',
                    label: 'Insights',
                    href: insightsIndex.url(),
                    icon: Sparkles,
                },
                {
                    key: 'recap',
                    label: 'Year in Sport',
                    href: recapIndex.url(),
                    icon: Trophy,
                },
            ],
        },
        {
            title: 'Explore',
            items: [
                {
                    key: 'activities',
                    label: 'All Activities',
                    href: activitiesIndex.url(),
                    icon: ListFilter,
                },
                {
                    key: 'heatmap',
                    label: 'Route Heatmap',
                    href: heatmapIndex.url(),
                    icon: Map,
                },
                {
                    key: 'routes',
                    label: 'Matched Routes',
                    href: routesIndex.url(),
                    icon: Route,
                },
                {
                    key: 'segments',
                    label: 'Segments & Climbs',
                    href: segmentsIndex.url(),
                    icon: Mountain,
                },
            ],
        },
    ];

    if (sportsNav.value.length > 0) {
        const sportItems: StudioNavItem[] = sportsNav.value.map((item) => {
            const hasPinnedChildren =
                pinSubDisciplines.value &&
                Array.isArray(item.children) &&
                item.children.length > 0;

            return {
                key: item.key,
                label: item.label,
                href: item.href,
                icon: resolveSportIcon(item.icon),
                accentHex: item.accent_hex,
                exact: hasPinnedChildren,
                children: hasPinnedChildren
                    ? item.children!.map((child) => ({
                          key: child.key,
                          label: child.label,
                          href: child.href,
                          icon: resolveSportIcon(child.icon),
                          accentHex: child.accent_hex,
                      }))
                    : undefined,
            };
        });

        groups.push({
            title: 'Sports',
            items: sportItems,
        });
    }

    groups.push({
        title: 'Planning',
        items: [
            {
                key: 'goals',
                label: 'Goals',
                href: goalsIndex.url(),
                icon: Target,
            },
            // Gear is hidden for now until Garmin Personal API exposes gear-service
            // (or we decide to maintain equipment manually).
            // {
            //     key: 'gear',
            //     label: 'Gear',
            //     href: gearIndex.url(),
            //     icon: Wrench,
            // },
        ],
    });

    return groups;
});

const mobileDrawerOpen = ref(false);
const isSyncPosting = ref(false);

const currentPath = computed<string>(() => page.url.split(/[?#]/)[0] || '/');

const sync = computed(() => page.props.sync);

const { publishEnrichments } = useEnrichmentQueueFeed();

const liveEnrichments = ref<EnrichmentQueueJobs | null>(
    page.props.sync?.enrichments ?? null,
);

watch(
    () => page.props.sync?.enrichments,
    (next) => {
        liveEnrichments.value = next ?? null;
    },
    { deep: true },
);

const isProviderConfigured = computed<boolean>(
    () => sync.value?.provider_configured !== false,
);

const isSyncRunning = computed<boolean>(
    () => sync.value?.status === 'running' || sync.value?.status === 'queued',
);

const isSyncing = computed<boolean>(
    () => isSyncPosting.value || isSyncRunning.value,
);

const activeEnrichmentJobs = computed<number>(
    () => liveEnrichments.value?.jobs.total ?? 0,
);

const hasActiveEnrichments = computed<boolean>(
    () => activeEnrichmentJobs.value > 0,
);

const enrichmentTooltip = computed<string | undefined>(() => {
    const jobs = liveEnrichments.value?.jobs;

    if (!jobs || jobs.total <= 0) {
        return undefined;
    }

    const parts: string[] = [];

    if (jobs.streams > 0) {
        parts.push(`${jobs.streams} streams`);
    }

    if (jobs.weather > 0) {
        parts.push(`${jobs.weather} weather`);
    }

    if (jobs.geocode > 0) {
        parts.push(`${jobs.geocode} geocode`);
    }

    if (jobs.default > 0) {
        parts.push(`${jobs.default} general`);
    }

    return parts.length > 0
        ? `Background processing: ${parts.join(', ')}`
        : `Background processing: ${jobs.total} queued`;
});

const isSyncFailed = computed<boolean>(
    () => !isSyncing.value && sync.value?.status === 'failed',
);

const isSyncInterrupted = computed<boolean>(
    () => !isSyncing.value && sync.value?.status === 'interrupted',
);

const syncLabel = computed<string>(() => {
    if (isSyncing.value) {
        return 'Syncing...';
    }

    if (isSyncFailed.value) {
        return 'Sync Error';
    }

    if (isSyncInterrupted.value) {
        return 'Interrupted';
    }

    if (!isProviderConfigured.value) {
        return 'Not Configured';
    }

    return 'Connected';
});

const syncDotClass = computed<string>(() => {
    if (isSyncing.value) {
        return 'animate-pulse bg-amber-500';
    }

    if (isSyncFailed.value) {
        return 'bg-rose-500';
    }

    if (isSyncInterrupted.value) {
        return 'bg-amber-500';
    }

    if (!isProviderConfigured.value) {
        return 'bg-zinc-400 dark:bg-zinc-500';
    }

    return 'bg-emerald-500';
});

const syncWindowDays = computed<number>(() => sync.value?.window_days ?? 7);
const syncWeightWindowDays = computed<number>(
    () => sync.value?.weight_window_days ?? 31,
);

const syncButtonTooltip = computed<string | undefined>(() => {
    if (!isProviderConfigured.value) {
        return 'Add your data provider credentials to the server configuration to enable syncing.';
    }

    if (isSyncInterrupted.value) {
        return sync.value?.type === 'backfill'
            ? 'Last historical backfill was interrupted before completing. Resume it in Settings.'
            : 'Last sync was interrupted before completing. Click Sync Now to run it again.';
    }

    return `Syncs recent data (last ${syncWindowDays.value} days of health, last ${syncWeightWindowDays.value} days of weight, and new activities). Use Historical Backfill in Settings for older history.`;
});

const lastSyncedLabel = computed<string>(() =>
    formatRelativeTime(sync.value?.last_synced_at),
);

const isDarkMode = computed<boolean>(() => resolvedAppearance.value === 'dark');

function isNavActive(
    item: Pick<StudioNavItem, 'href' | 'exact' | 'activePrefixes' | 'children'>,
): boolean {
    if (
        item.activePrefixes?.some((prefix) =>
            currentPath.value.startsWith(prefix),
        )
    ) {
        return true;
    }

    if (item.exact) {
        if (currentPath.value === item.href) {
            return true;
        }

        // If sub-disciplines are pinned, highlight parent when on an unpinned child path
        if (
            item.children &&
            item.children.length > 0 &&
            currentPath.value.startsWith(`${item.href}/`)
        ) {
            const matchesPinnedChild = item.children.some(
                (child) =>
                    currentPath.value === child.href ||
                    currentPath.value.startsWith(`${child.href}/`),
            );

            return !matchesPinnedChild;
        }

        return false;
    }

    return (
        currentPath.value === item.href ||
        currentPath.value.startsWith(`${item.href}/`)
    );
}

function toggleTheme(): void {
    updateAppearance(isDarkMode.value ? 'light' : 'dark');
}

function triggerSync(): void {
    if (isSyncing.value || !isProviderConfigured.value) {
        return;
    }

    router.post(
        syncStore.url(),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                isSyncPosting.value = true;
            },
            onFinish: () => {
                isSyncPosting.value = false;
            },
        },
    );
}

const SYNC_POLL_INTERVAL_MS = 2500;
const ENRICHMENT_POLL_INTERVAL_MS = 10000;

let pollTimer: ReturnType<typeof setInterval> | null = null;
let pollInFlight = false;
let lastPolledSyncRunning: boolean | null = null;

function stopSyncPolling(): void {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

async function pollSyncStatus(): Promise<void> {
    if (pollInFlight) {
        return;
    }

    pollInFlight = true;

    try {
        const response = await fetch(syncStatus.url(), {
            headers: {
                Accept: 'application/json',
            },
        });

        if (!response.ok) {
            return;
        }

        const data = (await response.json()) as {
            status?: string;
            enrichments?: EnrichmentQueueJobs;
        };

        // Page props only refresh once a reload completes, so track the last polled
        // sync state locally to avoid firing a second reload on the next tick.
        const wasSyncRunning = lastPolledSyncRunning ?? isSyncRunning.value;
        const wasEnriching = hasActiveEnrichments.value;

        if (data.enrichments) {
            liveEnrichments.value = data.enrichments;
            publishEnrichments(data.enrichments);
        }

        const nextSyncRunning =
            data.status === 'running' || data.status === 'queued';
        const nextEnriching = (data.enrichments?.jobs.total ?? 0) > 0;

        lastPolledSyncRunning = nextSyncRunning;

        if (!nextSyncRunning && !nextEnriching) {
            stopSyncPolling();
            lastPolledSyncRunning = null;

            if (wasSyncRunning || wasEnriching) {
                router.reload();
            }
        } else if (wasSyncRunning && !nextSyncRunning) {
            router.reload();
        }
    } catch {
        // Transient network error while polling; retry on next tick.
    } finally {
        pollInFlight = false;
    }
}

watch(
    (): number | null => {
        if (isSyncRunning.value) {
            return SYNC_POLL_INTERVAL_MS;
        }

        return hasActiveEnrichments.value ? ENRICHMENT_POLL_INTERVAL_MS : null;
    },
    (intervalMs) => {
        stopSyncPolling();

        if (intervalMs === null) {
            lastPolledSyncRunning = null;

            return;
        }

        pollTimer = setInterval(() => {
            void pollSyncStatus();
        }, intervalMs);
    },
    { immediate: true },
);

useBodyScrollLock(mobileDrawerOpen);

let desktopMediaQuery: MediaQueryList | null = null;

function handleDesktopMediaChange(event: MediaQueryListEvent): void {
    if (event.matches && mobileDrawerOpen.value) {
        mobileDrawerOpen.value = false;
    }
}

function handleDrawerKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && mobileDrawerOpen.value) {
        mobileDrawerOpen.value = false;
    }
}

watch(mobileDrawerOpen, (open) => {
    if (typeof document === 'undefined') {
        return;
    }

    if (open) {
        document.addEventListener('keydown', handleDrawerKeydown);
    } else {
        document.removeEventListener('keydown', handleDrawerKeydown);
    }
});

onMounted(() => {
    if (
        typeof window !== 'undefined' &&
        typeof window.matchMedia === 'function'
    ) {
        desktopMediaQuery = window.matchMedia('(min-width: 768px)');
        desktopMediaQuery.addEventListener('change', handleDesktopMediaChange);
    }
});

onUnmounted(() => {
    stopSyncPolling();
    desktopMediaQuery?.removeEventListener('change', handleDesktopMediaChange);
    desktopMediaQuery = null;

    if (typeof document !== 'undefined') {
        document.removeEventListener('keydown', handleDrawerKeydown);
    }
});

watch(
    () => page.url,
    () => {
        mobileDrawerOpen.value = false;
    },
);
</script>

<template>
    <div
        class="flex min-h-screen flex-col bg-[#f7f7f5] font-sans text-zinc-900 md:flex-row dark:bg-[#101012] dark:text-zinc-100"
    >
        <!-- Mobile Top Bar -->
        <header
            class="sticky top-0 z-30 flex items-center justify-between border-b border-zinc-200/90 bg-white/95 px-4 py-3 backdrop-blur-xs md:hidden dark:border-zinc-800/80 dark:bg-[#141417]/95"
        >
            <Link
                :href="dashboardHref"
                prefetch
                class="flex items-center gap-2.5"
            >
                <SplitlineMark />
                <span class="text-sm font-semibold tracking-tight">
                    {{ appName }}
                </span>
            </Link>

            <div class="flex items-center gap-1.5">
                <span
                    v-if="
                        isSyncing ||
                        isSyncFailed ||
                        isSyncInterrupted ||
                        hasActiveEnrichments
                    "
                    class="inline-flex items-center gap-1.5 rounded-md border border-zinc-200 bg-zinc-50 px-2 py-1 font-mono text-[10px] text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-300"
                    :title="
                        isSyncFailed
                            ? (sync?.error_message ?? 'Sync failed')
                            : isSyncInterrupted
                              ? syncButtonTooltip
                              : enrichmentTooltip
                    "
                >
                    <span :class="['size-1.5 rounded-full', syncDotClass]" />
                    <span v-if="isSyncing">Syncing</span>
                    <span v-else-if="isSyncFailed">Error</span>
                    <span v-else-if="isSyncInterrupted">Interrupted</span>
                    <span v-else>{{ activeEnrichmentJobs }}</span>
                </span>
                <button
                    type="button"
                    class="inline-flex size-8 cursor-pointer items-center justify-center rounded-md border border-zinc-200 bg-white text-zinc-600 transition-colors hover:bg-zinc-50 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                    :aria-label="
                        isDarkMode
                            ? 'Switch to light mode'
                            : 'Switch to dark mode'
                    "
                    @click="toggleTheme"
                >
                    <Sun v-if="isDarkMode" class="size-4" />
                    <Moon v-else class="size-4" />
                </button>
                <button
                    type="button"
                    class="inline-flex size-8 cursor-pointer items-center justify-center rounded-md border border-zinc-200 bg-white text-zinc-700 transition-colors hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-200 dark:hover:bg-zinc-800"
                    aria-label="Open navigation menu"
                    @click="mobileDrawerOpen = true"
                >
                    <Menu class="size-4" />
                </button>
            </div>
        </header>

        <!-- Mobile Slide-Over Drawer -->
        <div
            v-if="mobileDrawerOpen"
            class="fixed inset-0 z-50 flex md:hidden"
            role="dialog"
            aria-modal="true"
            aria-label="Navigation"
        >
            <div
                class="fixed inset-0 bg-zinc-950/50 backdrop-blur-xs"
                @click="mobileDrawerOpen = false"
            />
            <aside
                class="relative z-10 flex h-full w-64 max-w-[80vw] flex-col justify-between overflow-y-auto border-r border-zinc-200/90 bg-white p-4 dark:border-zinc-800/80 dark:bg-[#141417]"
            >
                <StudioSidebarContent
                    :app-name="appName"
                    :app-version="appVersion"
                    :dashboard-href="dashboardHref"
                    :settings-href="settingsHref"
                    :nav-groups="navGroups"
                    :is-nav-active="isNavActive"
                    :is-syncing="isSyncing"
                    :is-sync-failed="isSyncFailed"
                    :is-provider-configured="isProviderConfigured"
                    :sync-label="syncLabel"
                    :sync-dot-class="syncDotClass"
                    :sync-error-message="sync?.error_message"
                    :sync-button-tooltip="syncButtonTooltip"
                    :last-synced-label="lastSyncedLabel"
                    :has-active-enrichments="hasActiveEnrichments"
                    :active-enrichment-jobs="activeEnrichmentJobs"
                    :enrichment-tooltip="enrichmentTooltip"
                    show-close-button
                    @close="mobileDrawerOpen = false"
                    @trigger-sync="triggerSync"
                />
            </aside>
        </div>

        <!-- Desktop Slim Fixed Left Rail -->
        <aside
            class="sticky top-0 hidden h-screen w-56 shrink-0 border-r border-zinc-200/90 bg-white p-4 md:flex md:flex-col md:justify-between dark:border-zinc-800/80 dark:bg-[#141417]"
        >
            <StudioSidebarContent
                :app-name="appName"
                :app-version="appVersion"
                :dashboard-href="dashboardHref"
                :settings-href="settingsHref"
                :nav-groups="navGroups"
                :is-nav-active="isNavActive"
                :is-syncing="isSyncing"
                :is-sync-failed="isSyncFailed"
                :is-provider-configured="isProviderConfigured"
                :sync-label="syncLabel"
                :sync-dot-class="syncDotClass"
                :sync-error-message="sync?.error_message"
                :sync-button-tooltip="syncButtonTooltip"
                :last-synced-label="lastSyncedLabel"
                :has-active-enrichments="hasActiveEnrichments"
                :active-enrichment-jobs="activeEnrichmentJobs"
                :enrichment-tooltip="enrichmentTooltip"
                :is-dark-mode="isDarkMode"
                show-theme-toggle
                scrollable-nav
                @trigger-sync="triggerSync"
                @toggle-theme="toggleTheme"
            />
        </aside>

        <!-- Main Workspace -->
        <main class="min-w-0 flex-1 px-4 py-6 sm:px-6 lg:px-10">
            <div class="mx-auto max-w-[1440px]">
                <slot />
            </div>
        </main>

        <Toaster />
    </div>
</template>
