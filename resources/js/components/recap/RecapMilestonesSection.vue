<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    Award,
    Calendar,
    Flame,
    Footprints,
    Mountain,
    Route as RouteIcon,
    TrendingUp,
    Trophy,
} from '@lucide/vue';
import { type Component, computed } from 'vue';
import RouteMiniMap from '@/components/routes/RouteMiniMap.vue';
import {
    formatDurationClock,
    formatDurationHuman,
    formatNumber,
    formatShortDate,
    formatSignedDuration,
} from '@/lib/format';
import { climbCategoryMeta } from '@/lib/segments';
import { useUnits } from '@/lib/units';
import { show as showActivity } from '@/routes/activities';
import { show as routesShow } from '@/routes/routes';
import { show as showSegment } from '@/routes/segments';
import type { RecapMilestones, RecapPeaks } from '@/types/recap';
import type { ClimbCategory } from '@/types/segments';

const props = defineProps<{
    selectedYear: number;
    peaks: RecapPeaks;
    milestones: RecapMilestones;
}>();

const { formatDistanceCompact, formatElevation } = useUnits();

interface PeakCardItem {
    key: string;
    label: string;
    icon: Component;
    iconClass: string;
    hoverBorderClass: string;
    accentColor: string;
    href: string | null;
    value: string | null;
    subtitle: string | null;
    footerLeft: string | null;
    footerRight: string | null;
}

const peakCards = computed<PeakCardItem[]>(() => {
    const {
        longest_activity: longest,
        biggest_climb_activity: climb,
        highest_altitude_activity: highest,
        biggest_month: biggestMonth,
        most_calories_activity: calories,
        biggest_week: biggestWeek,
    } = props.peaks;

    const thirdCard: PeakCardItem = highest
        ? {
              key: 'highest',
              label: 'Highest Point',
              icon: Mountain,
              iconClass: 'text-sky-500',
              hoverBorderClass:
                  'hover:border-sky-500/45 dark:hover:border-sky-500/45',
              accentColor: highest.accent_hex || '#0ea5e9',
              href: showActivity.url(highest.id),
              value: formatElevation(highest.max_elevation),
              subtitle: highest.name,
              footerLeft: formatShortDate(highest.date),
              footerRight: highest.sport_label,
          }
        : biggestMonth
          ? {
                key: 'biggest-month',
                label: 'Biggest Month',
                icon: Calendar,
                iconClass: 'text-sky-500',
                hoverBorderClass: '',
                accentColor: '#0ea5e9',
                href: null,
                value: biggestMonth.label,
                subtitle: `${formatDistanceCompact(biggestMonth.distance_meters, 1)} · ${formatElevation(biggestMonth.elevation_gain)}`,
                footerLeft: `${biggestMonth.count} ${biggestMonth.count === 1 ? 'activity' : 'activities'}`,
                footerRight: formatDurationHuman(biggestMonth.duration_seconds),
            }
          : {
                key: 'highest',
                label: 'Highest Point',
                icon: Mountain,
                iconClass: 'text-sky-500',
                hoverBorderClass: '',
                accentColor: '',
                href: null,
                value: null,
                subtitle: null,
                footerLeft: null,
                footerRight: null,
            };

    return [
        {
            key: 'longest',
            label: 'Longest Distance',
            icon: Footprints,
            iconClass: 'text-emerald-500',
            hoverBorderClass:
                'hover:border-emerald-500/45 dark:hover:border-emerald-500/45',
            accentColor: longest?.accent_hex || '#10b981',
            href: longest ? showActivity.url(longest.id) : null,
            value: longest
                ? formatDistanceCompact(longest.distance_meters, 2)
                : null,
            subtitle: longest?.name ?? null,
            footerLeft: longest ? formatShortDate(longest.date) : null,
            footerRight: longest
                ? formatDurationHuman(longest.duration_seconds)
                : null,
        },
        {
            key: 'climb',
            label: 'Biggest Climb',
            icon: Mountain,
            iconClass: 'text-amber-500',
            hoverBorderClass:
                'hover:border-amber-500/45 dark:hover:border-amber-500/45',
            accentColor: climb?.accent_hex || '#f59e0b',
            href: climb ? showActivity.url(climb.id) : null,
            value: climb ? formatElevation(climb.elevation_gain) : null,
            subtitle: climb?.name ?? null,
            footerLeft: climb ? formatShortDate(climb.date) : null,
            footerRight: climb
                ? formatDistanceCompact(climb.distance_meters, 1)
                : null,
        },
        thirdCard,
        {
            key: 'calories',
            label: 'Most Calories',
            icon: Flame,
            iconClass: 'text-orange-500',
            hoverBorderClass:
                'hover:border-orange-500/45 dark:hover:border-orange-500/45',
            accentColor: calories?.accent_hex || '#f97316',
            href: calories ? showActivity.url(calories.id) : null,
            value: calories ? `${formatNumber(calories.calories)} kcal` : null,
            subtitle: calories?.name ?? null,
            footerLeft: calories ? formatShortDate(calories.date) : null,
            footerRight: calories
                ? formatDurationHuman(calories.duration_seconds)
                : null,
        },
        {
            key: 'biggest-week',
            label: 'Biggest Week',
            icon: TrendingUp,
            iconClass: 'text-violet-500',
            hoverBorderClass: '',
            accentColor: biggestWeek ? '#8b5cf6' : '',
            href: null,
            value: biggestWeek
                ? formatDistanceCompact(biggestWeek.distance_meters, 1)
                : null,
            subtitle: biggestWeek?.label ?? null,
            footerLeft: biggestWeek
                ? `${biggestWeek.count} ${biggestWeek.count === 1 ? 'activity' : 'activities'}`
                : null,
            footerRight: biggestWeek
                ? formatDurationHuman(biggestWeek.duration_seconds)
                : null,
        },
    ];
});

function formatClimbBadge(category: string | null): string | null {
    if (!category || category === 'uncategorized') {
        return null;
    }

    return climbCategoryMeta(category as ClimbCategory)?.shortLabel ?? null;
}
</script>

<template>
    <section class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
            <component
                :is="card.href ? Link : 'div'"
                v-for="card in peakCards"
                :key="card.key"
                :href="card.href ?? undefined"
                :prefetch="card.href ? true : undefined"
                :class="[
                    'group relative flex flex-col justify-between overflow-hidden rounded-xl border border-zinc-200/90 bg-white p-5 transition-colors dark:border-zinc-800/80 dark:bg-[#141417]',
                    card.hoverBorderClass,
                ]"
            >
                <div
                    class="absolute inset-x-0 top-0 h-1"
                    :class="!card.value && 'bg-zinc-200 dark:bg-zinc-800'"
                    :style="
                        card.value
                            ? { backgroundColor: card.accentColor }
                            : undefined
                    "
                />

                <div>
                    <div class="flex items-center justify-between">
                        <span
                            class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            {{ card.label }}
                        </span>
                        <component
                            :is="card.icon"
                            :class="['size-4', card.iconClass]"
                        />
                    </div>

                    <template v-if="card.value">
                        <p
                            class="mt-2.5 text-2xl font-bold tracking-tight text-zinc-950 tabular-nums dark:text-white"
                        >
                            {{ card.value }}
                        </p>

                        <div
                            v-if="card.href && card.subtitle"
                            class="mt-1.5 flex items-center gap-1 text-xs font-medium text-zinc-700 group-hover:text-emerald-600 dark:text-zinc-300 dark:group-hover:text-emerald-400"
                        >
                            <span class="truncate">{{ card.subtitle }}</span>
                            <ArrowUpRight
                                class="size-3.5 shrink-0 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5"
                            />
                        </div>
                        <p
                            v-else-if="card.subtitle"
                            class="mt-1.5 font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                        >
                            {{ card.subtitle }}
                        </p>
                    </template>
                    <p
                        v-else
                        class="mt-2.5 text-sm text-zinc-400 dark:text-zinc-500"
                    >
                        —
                    </p>
                </div>

                <div
                    v-if="card.value && (card.footerLeft || card.footerRight)"
                    class="mt-3.5 flex items-center justify-between border-t border-zinc-100 pt-2.5 font-mono text-[11px] text-zinc-500 tabular-nums dark:border-zinc-800/80 dark:text-zinc-400"
                >
                    <span>{{ card.footerLeft }}</span>
                    <span>{{ card.footerRight }}</span>
                </div>
            </component>
        </div>

        <div class="grid gap-4 xl:grid-cols-12">
            <div
                class="rounded-xl border border-zinc-200/90 bg-white p-5 xl:col-span-7 dark:border-zinc-800/80 dark:bg-[#141417]"
            >
                <div class="mb-4 flex items-center justify-between gap-2">
                    <h2
                        class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Best Efforts
                    </h2>

                    <span
                        v-if="milestones.all_time_prs_count > 0"
                        class="inline-flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/12 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-amber-700 tabular-nums dark:text-amber-300"
                    >
                        <Trophy class="size-3" />
                        {{ milestones.all_time_prs_count }} All-Time
                        {{ milestones.all_time_prs_count === 1 ? 'PR' : 'PRs' }}
                    </span>
                </div>

                <div
                    v-if="milestones.best_efforts.length === 0"
                    class="flex h-44 items-center justify-center rounded-xl border border-dashed border-zinc-200 font-mono text-xs text-zinc-400 dark:border-zinc-800 dark:text-zinc-500"
                >
                    No benchmark efforts recorded.
                </div>

                <div v-else class="grid gap-2.5 sm:grid-cols-2">
                    <Link
                        v-for="effort in milestones.best_efforts"
                        :key="effort.id"
                        :href="showActivity.url(effort.activity_id)"
                        prefetch
                        class="group flex items-start justify-between gap-3 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-3.5 transition-colors hover:border-emerald-500/40 hover:bg-white dark:border-zinc-800/80 dark:bg-zinc-900/40 dark:hover:border-emerald-500/40 dark:hover:bg-zinc-900"
                    >
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{
                                        backgroundColor: effort.accent_hex,
                                    }"
                                />
                                <span
                                    class="text-xs font-semibold text-zinc-900 dark:text-zinc-100"
                                >
                                    {{ effort.distance_label }}
                                </span>
                                <span
                                    v-if="effort.is_all_time_pr"
                                    class="rounded-sm bg-amber-500/15 px-1.5 py-0.5 font-mono text-[9px] font-bold tracking-wider text-amber-700 uppercase dark:text-amber-300"
                                >
                                    PR
                                </span>
                            </div>

                            <p
                                class="mt-1 truncate text-[11px] text-zinc-500 group-hover:text-zinc-700 dark:text-zinc-400 dark:group-hover:text-zinc-200"
                            >
                                {{ effort.activity_name }}
                            </p>

                            <p
                                class="mt-0.5 font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
                            >
                                {{ effort.sport_label }} ·
                                {{ formatShortDate(effort.achieved_at) }}
                            </p>
                        </div>

                        <div class="shrink-0 text-right">
                            <div class="flex items-center justify-end gap-1">
                                <span
                                    class="font-mono text-base font-bold text-zinc-950 tabular-nums dark:text-white"
                                >
                                    {{
                                        formatDurationClock(
                                            effort.elapsed_seconds,
                                        )
                                    }}
                                </span>
                                <ArrowUpRight
                                    class="size-3.5 text-zinc-400 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:text-emerald-500"
                                />
                            </div>

                            <div
                                v-if="
                                    effort.previous_best_seconds !== null &&
                                    effort.improvement_seconds !== null &&
                                    effort.improvement_seconds > 0
                                "
                                class="mt-1 flex flex-wrap items-center justify-end gap-1 font-mono text-[10px] tabular-nums"
                            >
                                <span class="text-zinc-400 dark:text-zinc-500">
                                    prev
                                    {{
                                        formatDurationClock(
                                            effort.previous_best_seconds,
                                        )
                                    }}
                                </span>
                                <span
                                    class="rounded-full border border-emerald-500/25 bg-emerald-500/12 px-1.5 py-0.5 text-[9px] font-semibold text-emerald-700 dark:text-emerald-300"
                                >
                                    {{
                                        formatSignedDuration(
                                            -effort.improvement_seconds,
                                            { compactUnderMinute: true },
                                        )
                                    }}
                                </span>
                            </div>
                        </div>
                    </Link>
                </div>
            </div>

            <div
                class="flex flex-col gap-4 rounded-xl border border-zinc-200/90 bg-white p-5 xl:col-span-5 dark:border-zinc-800/80 dark:bg-[#141417]"
            >
                <div class="flex items-center justify-between">
                    <h2
                        class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Routes & Segments
                    </h2>
                    <RouteIcon class="size-4 text-emerald-500" />
                </div>

                <div class="grid grid-cols-2 gap-2.5">
                    <div
                        class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-3 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                    >
                        <span
                            class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Matched Routes
                        </span>
                        <p
                            class="mt-1 text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                        >
                            {{
                                formatNumber(
                                    milestones.matched_routes_completed,
                                )
                            }}
                        </p>
                    </div>
                    <div
                        class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-3 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                    >
                        <span
                            class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Segment PRs
                        </span>
                        <p
                            class="mt-1 text-xl font-bold text-zinc-950 tabular-nums dark:text-white"
                        >
                            {{ formatNumber(milestones.segment_prs_count) }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="milestones.most_repeated_route"
                    class="space-y-2.5 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-3.5 dark:border-zinc-800/80 dark:bg-zinc-900/40"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span
                            class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Most Repeated Route
                        </span>
                        <span
                            class="rounded-full border border-emerald-500/25 bg-emerald-500/12 px-2 py-0.5 font-mono text-[10px] font-semibold text-emerald-700 tabular-nums dark:text-emerald-300"
                        >
                            {{ milestones.most_repeated_route.visits_in_year }}×
                            in {{ selectedYear }}
                        </span>
                    </div>

                    <RouteMiniMap
                        :encoded-polyline="
                            milestones.most_repeated_route.encoded_polyline
                        "
                        :accent-hex="milestones.most_repeated_route.accent_hex"
                        :is-loop="milestones.most_repeated_route.is_loop"
                    />

                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <Link
                                :href="
                                    routesShow.url(
                                        milestones.most_repeated_route.id,
                                    )
                                "
                                prefetch
                                class="inline-flex max-w-full items-center gap-1 text-sm font-semibold text-zinc-950 hover:text-emerald-600 dark:text-white dark:hover:text-emerald-400"
                            >
                                <span class="truncate">{{
                                    milestones.most_repeated_route.name
                                }}</span>
                                <ArrowUpRight class="size-3.5 shrink-0" />
                            </Link>
                            <p
                                v-if="
                                    milestones.most_repeated_route.place_label
                                "
                                class="truncate text-[11px] text-zinc-500 dark:text-zinc-400"
                            >
                                {{ milestones.most_repeated_route.place_label }}
                            </p>
                        </div>

                        <div
                            class="shrink-0 text-right font-mono text-[11px] text-zinc-500 tabular-nums dark:text-zinc-400"
                        >
                            <div>
                                {{
                                    formatDistanceCompact(
                                        milestones.most_repeated_route
                                            .distance_meters,
                                        1,
                                    )
                                }}
                            </div>
                            <div
                                v-if="
                                    milestones.most_repeated_route
                                        .elevation_gain
                                "
                            >
                                {{
                                    formatElevation(
                                        milestones.most_repeated_route
                                            .elevation_gain,
                                    )
                                }}
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="milestones.segment_prs.length > 0"
                    class="space-y-1.5"
                >
                    <p
                        class="font-mono text-[10px] tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Top Segment PRs
                    </p>
                    <Link
                        v-for="seg in milestones.segment_prs"
                        :key="seg.id"
                        :href="
                            showSegment.url(seg.segment_id, {
                                query: { year: selectedYear },
                            })
                        "
                        prefetch
                        class="group flex items-center justify-between gap-2 rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/40 px-3 py-2 text-xs transition-colors hover:border-emerald-500/40 hover:bg-white dark:border-zinc-800/70 dark:bg-zinc-900/30 dark:hover:border-emerald-500/40 dark:hover:bg-zinc-900"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <Award class="size-3.5 shrink-0 text-amber-500" />
                            <span
                                class="truncate font-medium text-zinc-900 dark:text-zinc-100"
                            >
                                {{ seg.segment_name }}
                            </span>
                            <span
                                v-if="formatClimbBadge(seg.climb_category)"
                                class="shrink-0 rounded-sm bg-amber-500/12 px-1.5 py-0.5 font-mono text-[9px] font-semibold text-amber-700 dark:text-amber-300"
                            >
                                {{ formatClimbBadge(seg.climb_category) }}
                            </span>
                        </div>

                        <span
                            class="shrink-0 font-mono text-xs font-semibold text-zinc-700 tabular-nums dark:text-zinc-200"
                        >
                            {{ formatDurationClock(seg.elapsed_seconds) }}
                        </span>
                    </Link>
                </div>

                <div
                    v-if="
                        !milestones.most_repeated_route &&
                        milestones.segment_prs.length === 0
                    "
                    class="flex flex-1 items-center justify-center rounded-xl border border-dashed border-zinc-200 py-8 font-mono text-xs text-zinc-400 dark:border-zinc-800 dark:text-zinc-500"
                >
                    No matched routes or segment PRs.
                </div>
            </div>
        </div>
    </section>
</template>
