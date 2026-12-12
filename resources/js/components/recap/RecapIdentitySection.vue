<script setup lang="ts">
import { computed } from 'vue';
import RecapDeltaPill from '@/components/recap/RecapDeltaPill.vue';
import RecapPersonaEmblem from '@/components/recap/RecapPersonaEmblem.vue';
import {
    formatDurationHuman,
    formatHoursCompact,
    formatNumber,
} from '@/lib/format';
import { resolveSportYoyDelta, type SportYoyDelta } from '@/lib/recap';
import { useUnits } from '@/lib/units';
import type {
    RecapLifetimeTotals,
    RecapPersona,
    RecapRhythm,
    RecapSportBreakdownItem,
    RecapYoy,
} from '@/types/recap';

const props = defineProps<{
    selectedYear: number;
    persona: RecapPersona | null;
    lifetime: RecapLifetimeTotals;
    sportBreakdown: RecapSportBreakdownItem[];
    rhythm: RecapRhythm;
    yoy: RecapYoy;
}>();

const { formatDistanceCompact, formatElevation } = useUnits();

const personaAccent = computed<string>(
    () => props.persona?.accent_hex ?? '#10b981',
);

const topSport = computed<RecapSportBreakdownItem | null>(
    () => props.sportBreakdown[0] ?? null,
);

const runnerUpSports = computed<RecapSportBreakdownItem[]>(() =>
    props.sportBreakdown.slice(1, 5),
);

const remainingSports = computed<RecapSportBreakdownItem[]>(() =>
    props.sportBreakdown.slice(5),
);

const lifetimeSinceCaption = computed<string>(() => {
    const { first_year, years_active, sports_count } = props.lifetime;
    const parts: string[] = [];

    if (first_year !== null) {
        parts.push(`Since ${first_year}`);
    }

    if (years_active > 0) {
        parts.push(`${years_active} ${years_active === 1 ? 'yr' : 'yrs'}`);
    }

    if (sports_count > 0) {
        parts.push(
            `${sports_count} ${sports_count === 1 ? 'sport' : 'sports'}`,
        );
    }

    return parts.join(' · ');
});

const yoyPeriodLabel = computed<string>(() =>
    props.yoy.is_ytd_comparison
        ? `vs ${props.yoy.previous_year} YTD`
        : `vs ${props.yoy.previous_year}`,
);

function sportDeltaTitle(delta: SportYoyDelta): string {
    const metricLabel =
        delta.metric === 'distance' ? 'Distance' : 'Moving time';

    return `${metricLabel} ${yoyPeriodLabel.value}`;
}
</script>

<template>
    <section class="grid gap-4 xl:grid-cols-12">
        <div
            class="relative flex flex-col justify-between overflow-hidden rounded-xl border border-zinc-200/90 bg-white p-6 xl:col-span-5 dark:border-zinc-800/80 dark:bg-[#141417]"
        >
            <div
                class="pointer-events-none absolute -top-20 -left-16 size-72 rounded-full blur-3xl"
                :style="{
                    background: `radial-gradient(circle, ${personaAccent}28 0%, transparent 70%)`,
                }"
                aria-hidden="true"
            />

            <div class="relative flex flex-1 flex-col justify-between">
                <template v-if="persona">
                    <div>
                        <span
                            class="inline-flex items-center gap-1.5 font-mono text-[11px] font-medium tracking-widest uppercase"
                            :style="{ color: persona.accent_hex }"
                        >
                            {{ selectedYear }} Persona
                        </span>

                        <div class="mt-5 flex items-center gap-4">
                            <div
                                class="relative flex size-20 shrink-0 items-center justify-center rounded-2xl border border-zinc-200/80 bg-[#f7f7f5]/90 text-zinc-900 dark:border-zinc-800/80 dark:bg-zinc-900/70 dark:text-zinc-100"
                                :style="{
                                    boxShadow: `inset 0 0 28px ${persona.accent_hex}1c`,
                                }"
                            >
                                <RecapPersonaEmblem
                                    :persona-key="persona.key"
                                    :accent-hex="persona.accent_hex"
                                    :size="64"
                                />
                            </div>

                            <div class="min-w-0">
                                <h2
                                    class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-white"
                                >
                                    {{ persona.title }}
                                </h2>
                            </div>
                        </div>
                    </div>

                    <div
                        class="mt-5 flex items-center justify-between gap-4 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/90 px-4 py-3 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                    >
                        <div class="flex min-w-0 items-center gap-3">
                            <span
                                class="h-7 w-1 shrink-0 rounded-full"
                                :style="{
                                    backgroundColor: persona.accent_hex,
                                }"
                            />
                            <span
                                class="font-mono text-[10px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                            >
                                {{ persona.stat_label }}
                            </span>
                        </div>
                        <span
                            class="shrink-0 font-mono text-base font-bold tracking-tight text-zinc-950 tabular-nums dark:text-white"
                        >
                            {{ persona.stat_value }}
                        </span>
                    </div>
                </template>

                <div
                    class="mt-5 border-t border-zinc-200/80 pt-4 dark:border-zinc-800/80"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
                    >
                        <span
                            class="font-mono text-[10px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                        >
                            Lifetime Totals
                        </span>
                        <span
                            v-if="lifetimeSinceCaption"
                            class="font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                        >
                            {{ lifetimeSinceCaption }}
                        </span>
                    </div>

                    <div class="mt-3 grid grid-cols-3 gap-3 tabular-nums">
                        <div>
                            <p
                                class="text-sm font-bold text-zinc-950 dark:text-white"
                            >
                                {{
                                    formatDistanceCompact(
                                        lifetime.distance_meters,
                                        0,
                                    )
                                }}
                            </p>
                            <p
                                class="font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                            >
                                Distance
                            </p>
                        </div>

                        <div>
                            <p
                                class="text-sm font-bold text-zinc-950 dark:text-white"
                            >
                                {{
                                    formatHoursCompact(
                                        lifetime.duration_seconds,
                                    )
                                }}
                            </p>
                            <p
                                class="font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                            >
                                Moving time
                            </p>
                        </div>

                        <div>
                            <p
                                class="text-sm font-bold text-zinc-950 dark:text-white"
                            >
                                {{ formatNumber(lifetime.activities) }}
                            </p>
                            <p
                                class="font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                            >
                                Activities
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div
            class="flex flex-col rounded-xl border border-zinc-200/90 bg-white p-6 xl:col-span-7 dark:border-zinc-800/80 dark:bg-[#141417]"
        >
            <div
                class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="flex items-baseline gap-2">
                    <h2
                        class="font-mono text-[11px] font-medium tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Top Sports
                    </h2>
                    <span
                        class="font-mono text-[11px] text-zinc-400 tabular-nums dark:text-zinc-500"
                    >
                        {{ sportBreakdown.length }}
                        {{ sportBreakdown.length === 1 ? 'sport' : 'sports' }}
                    </span>
                </div>

                <div
                    v-if="rhythm.indoor_count > 0 || rhythm.outdoor_count > 0"
                    class="inline-flex items-center gap-1.5 self-start rounded-full border border-zinc-200/80 bg-[#f7f7f5] px-3 py-1 font-mono text-[11px] text-zinc-600 tabular-nums sm:self-auto dark:border-zinc-800/80 dark:bg-zinc-900/60 dark:text-zinc-300"
                >
                    <span class="size-1.5 rounded-full bg-emerald-500" />
                    <span>{{ Math.round(rhythm.outdoor_pct) }}% outdoor</span>
                    <template v-if="rhythm.indoor_count > 0">
                        <span class="text-zinc-300 dark:text-zinc-600">·</span>
                        <span>
                            {{ formatNumber(rhythm.indoor_count) }} indoor
                        </span>
                    </template>
                </div>
            </div>

            <div
                class="mt-4 flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800/90"
            >
                <div
                    v-for="sport in sportBreakdown"
                    :key="sport.key"
                    class="h-full transition-all first:rounded-l-full last:rounded-r-full"
                    :style="{
                        width: `${sport.share_pct}%`,
                        minWidth: sport.share_pct > 0 ? '4px' : '0px',
                        backgroundColor: sport.accent_hex,
                    }"
                    :title="`${sport.label}: ${sport.share_pct.toFixed(1)}%`"
                />
            </div>

            <div
                v-if="topSport"
                class="mt-4 grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2"
            >
                <div
                    class="col-span-full flex flex-col justify-between rounded-xl border p-5"
                    :style="{
                        backgroundColor: `${topSport.accent_hex}10`,
                        borderColor: `${topSport.accent_hex}33`,
                    }"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div class="flex min-w-0 items-center gap-2.5">
                            <span
                                class="inline-flex items-center rounded-md px-2 py-0.5 font-mono text-[11px] font-bold text-white tabular-nums"
                                :style="{
                                    backgroundColor: topSport.accent_hex,
                                }"
                            >
                                #1
                            </span>
                            <h3
                                class="truncate text-lg font-bold tracking-tight text-zinc-950 dark:text-white"
                            >
                                {{ topSport.label }}
                            </h3>
                        </div>

                        <div class="flex items-center gap-2">
                            <RecapDeltaPill
                                v-if="resolveSportYoyDelta(topSport)"
                                :pct="resolveSportYoyDelta(topSport)!.pct"
                                :title="
                                    sportDeltaTitle(
                                        resolveSportYoyDelta(topSport)!,
                                    )
                                "
                            />
                            <span
                                class="font-mono text-sm font-bold text-zinc-900 tabular-nums dark:text-zinc-100"
                            >
                                {{ topSport.share_pct.toFixed(1) }}%
                            </span>
                        </div>
                    </div>

                    <div
                        class="mt-4 flex flex-wrap items-baseline gap-x-6 gap-y-1.5 tabular-nums"
                    >
                        <span
                            v-if="topSport.distance_meters > 0"
                            class="text-3xl font-bold tracking-tight text-zinc-950 dark:text-white"
                        >
                            {{
                                formatDistanceCompact(
                                    topSport.distance_meters,
                                    1,
                                )
                            }}
                        </span>
                        <span
                            :class="
                                topSport.distance_meters > 0
                                    ? 'text-xl font-semibold tracking-tight text-zinc-700 dark:text-zinc-200'
                                    : 'text-3xl font-bold tracking-tight text-zinc-950 dark:text-white'
                            "
                        >
                            {{ formatDurationHuman(topSport.duration_seconds) }}
                        </span>
                    </div>

                    <div
                        class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-[11px] text-zinc-600 tabular-nums dark:text-zinc-300"
                    >
                        <span>
                            {{ formatNumber(topSport.count) }}
                            {{
                                topSport.count === 1 ? 'activity' : 'activities'
                            }}
                        </span>
                        <template v-if="topSport.elevation_gain > 0">
                            <span class="text-zinc-300 dark:text-zinc-600">
                                ·
                            </span>
                            <span>
                                {{ formatElevation(topSport.elevation_gain) }}
                                elev
                            </span>
                        </template>
                        <template v-if="topSport.avg_duration_seconds > 0">
                            <span class="text-zinc-300 dark:text-zinc-600">
                                ·
                            </span>
                            <span>
                                avg
                                {{
                                    formatDurationHuman(
                                        topSport.avg_duration_seconds,
                                    )
                                }}
                            </span>
                        </template>
                    </div>
                </div>

                <div
                    v-for="(sport, index) in runnerUpSports"
                    :key="sport.key"
                    class="flex flex-col justify-between rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/80 p-4 dark:border-zinc-800/80 dark:bg-zinc-900/50"
                >
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2">
                                <span
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{
                                        backgroundColor: sport.accent_hex,
                                    }"
                                />
                                <span
                                    class="truncate text-sm font-semibold text-zinc-950 dark:text-zinc-100"
                                >
                                    {{ sport.label }}
                                </span>
                                <span
                                    class="font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                                >
                                    #{{ index + 2 }}
                                </span>
                            </div>

                            <span
                                class="shrink-0 font-mono text-xs font-semibold text-zinc-700 tabular-nums dark:text-zinc-200"
                            >
                                {{ sport.share_pct.toFixed(1) }}%
                            </span>
                        </div>

                        <div
                            class="mt-2.5 flex flex-wrap items-baseline gap-x-2.5 gap-y-0.5 tabular-nums"
                        >
                            <span
                                v-if="sport.distance_meters > 0"
                                class="text-lg font-bold tracking-tight text-zinc-950 dark:text-white"
                            >
                                {{
                                    formatDistanceCompact(
                                        sport.distance_meters,
                                        1,
                                    )
                                }}
                            </span>
                            <span
                                :class="
                                    sport.distance_meters > 0
                                        ? 'font-mono text-xs text-zinc-500 dark:text-zinc-400'
                                        : 'text-lg font-bold tracking-tight text-zinc-950 dark:text-white'
                                "
                            >
                                {{
                                    formatDurationHuman(sport.duration_seconds)
                                }}
                            </span>
                        </div>
                    </div>

                    <div
                        class="mt-3 flex items-center justify-between gap-2 border-t border-zinc-200/70 pt-2.5 dark:border-zinc-800/70"
                    >
                        <span
                            class="font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                        >
                            {{ formatNumber(sport.count) }}
                            {{ sport.count === 1 ? 'activity' : 'activities' }}
                        </span>

                        <RecapDeltaPill
                            v-if="resolveSportYoyDelta(sport)"
                            :pct="resolveSportYoyDelta(sport)!.pct"
                            compact
                            :title="
                                sportDeltaTitle(resolveSportYoyDelta(sport)!)
                            "
                        />
                    </div>
                </div>
            </div>

            <div
                v-if="remainingSports.length > 0"
                class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-zinc-200/75 pt-3 font-mono text-[11px] text-zinc-500 dark:border-zinc-800/75 dark:text-zinc-400"
            >
                <span class="text-zinc-400 dark:text-zinc-500">
                    +{{ remainingSports.length }} more:
                </span>
                <span
                    v-for="sport in remainingSports"
                    :key="sport.key"
                    class="inline-flex items-center gap-1.5 tabular-nums"
                >
                    <span
                        class="size-1.5 rounded-full"
                        :style="{ backgroundColor: sport.accent_hex }"
                    />
                    <span>{{ sport.label }}</span>
                    <span class="text-zinc-400 dark:text-zinc-500">
                        {{ sport.share_pct.toFixed(1) }}%
                    </span>
                </span>
            </div>
        </div>
    </section>
</template>
