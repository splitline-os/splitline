<script setup lang="ts">
import { Footprints } from '@lucide/vue';
import { computed } from 'vue';
import InfoPopover from '@/components/InfoPopover.vue';
import MetricTile from '@/components/activities/MetricTile.vue';
import { formatNumber } from '@/lib/format';
import { isFiniteNumber } from '@/lib/units';
import type { SensorAnalyticsPayload } from '@/types/activity';

type RunningAnalytics = NonNullable<SensorAnalyticsPayload['running']>;

const CARD_CLASS =
    'rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40';

const props = defineProps<{
    running: RunningAnalytics;
}>();

const hasFlightDuty = computed<boolean>(
    () =>
        isFiniteNumber(props.running.avg_flight_time_ms) ||
        isFiniteNumber(props.running.avg_duty_factor_pct),
);

const hasRunningEffectiveness = computed<boolean>(() =>
    isFiniteNumber(props.running.running_effectiveness),
);
</script>

<template>
    <div class="space-y-3">
        <div class="flex items-center gap-1.5">
            <Footprints class="size-3.5 text-emerald-500" />
            <h3
                class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
            >
                Running Biomechanics
            </h3>
        </div>

        <div
            class="grid grid-cols-1 gap-3"
            :class="
                hasFlightDuty && hasRunningEffectiveness ? 'lg:grid-cols-2' : ''
            "
        >
            <!-- Flight Time & Duty Factor -->
            <div v-if="hasFlightDuty" :class="CARD_CLASS">
                <div class="mb-2.5 flex items-center gap-1">
                    <span
                        class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Flight Time &amp; Duty Factor
                    </span>
                    <InfoPopover topic="flight_duty_factor" />
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <MetricTile
                        v-if="isFiniteNumber(running.avg_flight_time_ms)"
                        label="Avg Flight"
                        :value="`${Math.round(running.avg_flight_time_ms)} ms`"
                    />
                    <MetricTile
                        v-if="isFiniteNumber(running.avg_duty_factor_pct)"
                        label="Duty Factor"
                        :value="`${formatNumber(running.avg_duty_factor_pct, 1)}%`"
                    />
                </div>
            </div>

            <!-- Running Effectiveness (unitless) -->
            <div
                v-if="
                    hasRunningEffectiveness &&
                    isFiniteNumber(running.running_effectiveness)
                "
                class="flex flex-col justify-center"
                :class="CARD_CLASS"
            >
                <MetricTile
                    label="Running Effectiveness"
                    info-topic="running_effectiveness"
                    :value="formatNumber(running.running_effectiveness, 2)"
                />
            </div>
        </div>
    </div>
</template>
