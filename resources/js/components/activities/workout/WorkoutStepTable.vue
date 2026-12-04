<script setup lang="ts">
import type {
    PlannedStepRow,
    WorkoutStepRow,
} from '@/components/activities/workout/workoutFormatting';

withDefaults(
    defineProps<{
        rows: WorkoutStepRow[];
        plannedRows?: PlannedStepRow[];
        fallbackHrZoneText?: string | null;
        isPrimaryHrTargeted: boolean;
        usesPace: boolean;
        stepsHavePower: boolean;
        stepsHaveFormOrHrr: boolean;
        selectedRowKey: string | null;
        canHighlightMap: boolean;
    }>(),
    {
        plannedRows: () => [],
        fallbackHrZoneText: null,
    },
);

const emit = defineEmits<{
    selectStep: [stepNumber: number];
}>();
</script>

<template>
    <div class="space-y-4">
        <div
            v-if="rows.length > 0"
            class="overflow-hidden rounded-lg border border-zinc-200/80 dark:border-zinc-800/80"
        >
            <div
                class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200/80 bg-[#f7f7f5]/80 px-3.5 py-2.5 dark:border-zinc-800/80 dark:bg-zinc-900/50"
            >
                <span
                    class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Target vs Actual by Step
                </span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm tabular-nums">
                    <thead
                        class="border-b border-zinc-200/80 bg-[#f7f7f5]/60 font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/40 dark:text-zinc-400"
                    >
                        <tr>
                            <th
                                class="px-3.5 py-2 font-medium whitespace-nowrap"
                            >
                                #
                            </th>
                            <th
                                class="px-3.5 py-2 font-medium whitespace-nowrap"
                            >
                                Phase
                            </th>
                            <th
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                Duration
                            </th>
                            <th
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                Target
                            </th>
                            <th
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                Actual
                            </th>
                            <th
                                class="px-3.5 py-2 font-medium whitespace-nowrap"
                            >
                                In Target
                            </th>
                            <th
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                {{
                                    isPrimaryHrTargeted
                                        ? usesPace
                                            ? 'Pace'
                                            : 'Speed'
                                        : 'Avg / Max HR'
                                }}
                            </th>
                            <th
                                v-if="stepsHavePower"
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                Power
                            </th>
                            <th
                                v-if="stepsHaveFormOrHrr"
                                class="px-3.5 py-2 text-right font-medium whitespace-nowrap"
                            >
                                Form / HRR
                            </th>
                        </tr>
                    </thead>

                    <tbody
                        class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
                    >
                        <tr
                            v-for="row in rows"
                            :key="row.rowKey"
                            :tabindex="canHighlightMap ? 0 : undefined"
                            :aria-current="
                                canHighlightMap && selectedRowKey === row.rowKey
                                    ? 'true'
                                    : undefined
                            "
                            :data-selected="
                                canHighlightMap && selectedRowKey === row.rowKey
                                    ? 'true'
                                    : undefined
                            "
                            class="transition-colors"
                            :class="[
                                canHighlightMap
                                    ? 'cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-zinc-500 focus-visible:[&>td]:ring-1 focus-visible:[&>td]:ring-zinc-500 focus-visible:[&>td]:ring-inset'
                                    : '',
                                selectedRowKey === row.rowKey
                                    ? 'bg-indigo-50/75 dark:bg-indigo-500/12'
                                    : 'hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40',
                            ]"
                            @click="
                                canHighlightMap &&
                                emit('selectStep', row.stepNumber)
                            "
                            @keydown.enter.self.prevent="
                                canHighlightMap &&
                                !$event.repeat &&
                                emit('selectStep', row.stepNumber)
                            "
                            @keydown.space.self.prevent="
                                canHighlightMap &&
                                !$event.repeat &&
                                emit('selectStep', row.stepNumber)
                            "
                        >
                            <td
                                class="px-3.5 py-2.5 font-medium whitespace-nowrap text-zinc-500 dark:text-zinc-400"
                            >
                                {{ row.stepNumber }}
                            </td>

                            <td class="px-3.5 py-2.5 whitespace-nowrap">
                                <span
                                    class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                    :class="row.phaseBadgeClass"
                                >
                                    {{ row.phaseLabel }}
                                </span>
                            </td>

                            <td
                                class="px-3.5 py-2.5 text-right whitespace-nowrap"
                            >
                                <div class="text-zinc-900 dark:text-zinc-100">
                                    {{ row.actualDurationText }}
                                </div>
                                <div
                                    v-if="row.plannedDurationText"
                                    class="text-[10px] text-zinc-400 dark:text-zinc-500"
                                >
                                    {{ row.plannedDurationText }}
                                </div>
                            </td>

                            <td
                                class="px-3.5 py-2.5 text-right whitespace-nowrap text-zinc-600 dark:text-zinc-300"
                            >
                                {{ row.targetText }}
                            </td>

                            <td
                                class="px-3.5 py-2.5 text-right whitespace-nowrap"
                            >
                                <div
                                    class="font-semibold"
                                    :class="row.actualToneClass"
                                >
                                    {{ row.actualPrimary }}
                                </div>
                                <div
                                    v-if="row.actualSub"
                                    class="text-[10px] text-zinc-400 dark:text-zinc-500"
                                >
                                    {{ row.actualSub }}
                                </div>
                            </td>

                            <td class="px-3.5 py-2.5 whitespace-nowrap">
                                <div
                                    v-if="row.hasComplianceBar"
                                    class="flex min-w-36 items-center gap-2"
                                >
                                    <div
                                        class="flex h-1.5 w-16 shrink-0 overflow-hidden rounded-full bg-zinc-200/80 dark:bg-zinc-800"
                                    >
                                        <div
                                            v-if="row.complianceBelowPct > 0"
                                            class="h-full bg-sky-500"
                                            :style="{
                                                width: `${row.complianceBelowPct}%`,
                                            }"
                                        />
                                        <div
                                            v-if="row.complianceInTargetPct > 0"
                                            class="h-full bg-emerald-500"
                                            :style="{
                                                width: `${row.complianceInTargetPct}%`,
                                            }"
                                        />
                                        <div
                                            v-if="row.complianceAbovePct > 0"
                                            class="h-full bg-rose-500"
                                            :style="{
                                                width: `${row.complianceAbovePct}%`,
                                            }"
                                        />
                                    </div>
                                    <span
                                        class="w-9 text-right text-[11px] font-semibold text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{ row.inTargetPctText }}
                                    </span>
                                    <span
                                        class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                        :class="row.statusBadgeClass"
                                    >
                                        {{ row.statusLabel }}
                                    </span>
                                </div>
                                <span
                                    v-else
                                    class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                    :class="row.statusBadgeClass"
                                >
                                    {{ row.statusLabel }}
                                </span>
                            </td>

                            <td
                                class="px-3.5 py-2.5 text-right whitespace-nowrap"
                            >
                                <template v-if="isPrimaryHrTargeted">
                                    <div
                                        class="text-zinc-800 dark:text-zinc-200"
                                    >
                                        {{ row.secondaryPaceText }}
                                    </div>
                                    <div
                                        v-if="row.secondaryGapText"
                                        class="text-[10px] text-zinc-400 dark:text-zinc-500"
                                    >
                                        {{ row.secondaryGapText }}
                                    </div>
                                </template>
                                <template v-else>
                                    <span
                                        v-if="row.avgHrText !== null"
                                        class="text-rose-600 dark:text-rose-400"
                                    >
                                        {{ row.avgHrText }}
                                    </span>
                                    <span
                                        v-else
                                        class="text-zinc-400 dark:text-zinc-500"
                                    >
                                        —
                                    </span>
                                    <span
                                        v-if="row.maxHrText !== null"
                                        class="text-zinc-400 dark:text-zinc-500"
                                    >
                                        / {{ row.maxHrText }}
                                    </span>
                                </template>
                            </td>

                            <td
                                v-if="stepsHavePower"
                                class="px-3.5 py-2.5 text-right whitespace-nowrap text-zinc-700 dark:text-zinc-300"
                            >
                                {{ row.powerText }}
                            </td>

                            <td
                                v-if="stepsHaveFormOrHrr"
                                class="px-3.5 py-2.5 text-right text-[11px] whitespace-nowrap text-zinc-600 dark:text-zinc-400"
                            >
                                <div v-if="row.formText">
                                    {{ row.formText }}
                                </div>
                                <div
                                    v-if="row.hrr"
                                    class="text-[10px]"
                                    :class="row.hrr.colorClass"
                                >
                                    {{ row.hrr.text }}
                                </div>
                                <span
                                    v-if="!row.formText && !row.hrr"
                                    class="text-zinc-400 dark:text-zinc-500"
                                >
                                    —
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Fallback Planned Workout Metadata (Un-resynced activity) -->
        <template v-else>
            <div
                v-if="fallbackHrZoneText"
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-500/25 bg-emerald-500/5 px-3.5 py-2.5 font-mono text-xs dark:border-emerald-400/20 dark:bg-emerald-500/10"
            >
                <span
                    class="text-[11px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Planned Target HR Zone
                </span>
                <span
                    class="font-semibold text-emerald-700 tabular-nums dark:text-emerald-300"
                >
                    {{ fallbackHrZoneText }}
                </span>
            </div>

            <div
                v-if="plannedRows.length > 0"
                class="overflow-hidden rounded-lg border border-zinc-200/80 dark:border-zinc-800/80"
            >
                <div
                    class="border-b border-zinc-200/80 bg-[#f7f7f5]/80 px-3.5 py-2.5 font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/50 dark:text-zinc-400"
                >
                    Planned Workout Steps
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm tabular-nums">
                        <thead
                            class="border-b border-zinc-200/80 bg-[#f7f7f5]/60 font-mono text-[11px] tracking-wider text-zinc-500 uppercase dark:border-zinc-800/80 dark:bg-zinc-900/40 dark:text-zinc-400"
                        >
                            <tr>
                                <th class="px-3.5 py-2 font-medium">#</th>
                                <th class="px-3.5 py-2 font-medium">Phase</th>
                                <th class="px-3.5 py-2 text-right font-medium">
                                    Duration
                                </th>
                                <th class="px-3.5 py-2 text-right font-medium">
                                    Target
                                </th>
                            </tr>
                        </thead>
                        <tbody
                            class="divide-y divide-zinc-100 font-mono text-xs dark:divide-zinc-800/80"
                        >
                            <tr
                                v-for="pStep in plannedRows"
                                :key="pStep.key"
                                class="hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40"
                            >
                                <td
                                    class="px-3.5 py-2 text-zinc-500 dark:text-zinc-400"
                                >
                                    {{ pStep.indexLabel }}
                                </td>
                                <td class="px-3.5 py-2">
                                    <span
                                        class="inline-flex items-center gap-1.5"
                                    >
                                        <span
                                            class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] leading-none font-medium"
                                            :class="pStep.phaseBadgeClass"
                                        >
                                            {{ pStep.phaseLabel }}
                                        </span>
                                        <span
                                            v-if="pStep.repeatCount"
                                            class="text-[11px] font-semibold text-zinc-500 dark:text-zinc-400"
                                        >
                                            ×{{ pStep.repeatCount }}
                                        </span>
                                    </span>
                                </td>
                                <td
                                    class="px-3.5 py-2 text-right text-zinc-800 dark:text-zinc-200"
                                >
                                    {{ pStep.durationText }}
                                </td>
                                <td
                                    class="px-3.5 py-2 text-right text-zinc-600 dark:text-zinc-300"
                                >
                                    {{ pStep.targetText }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <p class="font-mono text-[11px] text-zinc-400 dark:text-zinc-500">
                Re-sync FIT streams to compute second-by-second target
                compliance and step execution metrics.
            </p>
        </template>
    </div>
</template>
