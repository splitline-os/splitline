import {
    formatDurationClock,
    formatHrRecovery,
    formatNumber,
    type HrRecoveryFormatted,
} from '@/lib/format';
import { intensityStyle } from '@/lib/telemetry';
import {
    formatDistance,
    formatPace,
    formatPaceFromSecondsPerKm,
    formatSpeed,
    formatSpeedOrPace,
    formatStride,
    isFiniteNumber,
    paceSecondsFromMps,
    paceUnit,
    speedFromMps,
    speedUnit,
    type UnitSystem,
} from '@/lib/units';
import type { WorkoutExecutionStep, WorkoutStepMeta } from '@/types/activity';

export interface WorkoutTimelineItem {
    stepNumber: number;
    rowKey: string;
    durationSeconds: number;
    durationText: string;
    showDurationLabel: boolean;
    barClass: string;
    tooltip: string;
}

export interface WorkoutStepRow {
    stepNumber: number;
    rowKey: string;
    phaseLabel: string;
    phaseBadgeClass: string;
    actualDurationText: string;
    plannedDurationText: string | null;
    targetText: string;
    actualPrimary: string;
    actualSub: string | null;
    actualToneClass: string;
    hasComplianceBar: boolean;
    complianceBelowPct: number;
    complianceInTargetPct: number;
    complianceAbovePct: number;
    inTargetPctText: string;
    statusLabel: string;
    statusBadgeClass: string;
    secondaryPaceText: string;
    secondaryGapText: string | null;
    avgHrText: string | null;
    maxHrText: string | null;
    powerText: string;
    formText: string | null;
    hrr: HrRecoveryFormatted | null;
}

export interface PlannedStepRow {
    key: string;
    indexLabel: number;
    phaseLabel: string;
    phaseBadgeClass: string;
    repeatCount: number | null;
    durationText: string;
    targetText: string;
}

function formatPaceClockOnly(mps: number, units: UnitSystem): string | null {
    const sec = paceSecondsFromMps(mps, units);

    if (sec === null || !Number.isFinite(sec) || sec <= 0) {
        return null;
    }

    const total = Math.round(sec);
    const mins = Math.floor(total / 60);
    const secs = total % 60;

    return `${mins}:${String(secs).padStart(2, '0')}`;
}

export function formatWorkoutTargetRange(
    targetType: string | null | undefined,
    low: number | null | undefined,
    high: number | null | undefined,
    options: { usesPace: boolean; isRunning: boolean; units: UnitSystem },
): string {
    const normalized = (targetType ?? '').toLowerCase();

    if (!normalized || normalized === 'open') {
        return 'Open';
    }

    const hasLow = isFiniteNumber(low);
    const hasHigh = isFiniteNumber(high);

    if (!hasLow && !hasHigh) {
        return 'Open';
    }

    const { usesPace, isRunning, units } = options;

    if (normalized === 'speed') {
        if (usesPace) {
            if (hasLow && hasHigh && low > 0 && high > 0) {
                const slowSpeed = Math.min(low, high);
                const fastSpeed = Math.max(low, high);
                const fastText = formatPaceClockOnly(fastSpeed, units);
                const slowText = formatPaceClockOnly(slowSpeed, units);

                if (fastText && slowText) {
                    const suffix = paceUnit(units);

                    return fastText === slowText
                        ? `${fastText} ${suffix}`
                        : `${fastText}–${slowText} ${suffix}`;
                }
            }

            if (hasHigh && high > 0) {
                return `≥ ${formatPace(high, units)}`;
            }

            if (hasLow && low > 0) {
                return `≤ ${formatPace(low, units)}`;
            }

            return 'Open';
        }

        if (hasLow && hasHigh) {
            const slowVal = speedFromMps(Math.min(low, high), units);
            const fastVal = speedFromMps(Math.max(low, high), units);

            return `${slowVal.toFixed(1)}–${fastVal.toFixed(1)} ${speedUnit(units)}`;
        }

        if (hasLow) {
            return `≥ ${formatSpeed(low, units, 1)}`;
        }

        return `≤ ${formatSpeed(high, units, 1)}`;
    }

    if (normalized === 'heart_rate') {
        if (hasLow && hasHigh) {
            const lo = Math.round(Math.min(low, high));
            const hi = Math.round(Math.max(low, high));

            return lo === hi ? `${lo} bpm` : `${lo}–${hi} bpm`;
        }

        return hasLow
            ? `≥ ${Math.round(low)} bpm`
            : `≤ ${Math.round(high!)} bpm`;
    }

    if (normalized === 'power') {
        if (hasLow && hasHigh) {
            const lo = Math.round(Math.min(low, high));
            const hi = Math.round(Math.max(low, high));

            return lo === hi ? `${lo} W` : `${lo}–${hi} W`;
        }

        return hasLow ? `≥ ${Math.round(low)} W` : `≤ ${Math.round(high!)} W`;
    }

    if (normalized === 'cadence') {
        const unit = isRunning ? 'spm' : 'rpm';

        if (hasLow && hasHigh) {
            const lo = Math.round(Math.min(low, high));
            const hi = Math.round(Math.max(low, high));

            return lo === hi ? `${lo} ${unit}` : `${lo}–${hi} ${unit}`;
        }

        return hasLow
            ? `≥ ${Math.round(low)} ${unit}`
            : `≤ ${Math.round(high!)} ${unit}`;
    }

    return 'Open';
}

function stepStatusBadge(step: WorkoutExecutionStep): {
    label: string;
    classes: string;
} {
    if (step.status === 'on_target') {
        return {
            label: 'On Target',
            classes:
                'border-emerald-500/35 bg-emerald-500/10 text-emerald-700 dark:border-emerald-400/30 dark:bg-emerald-500/15 dark:text-emerald-300',
        };
    }

    if (step.status === 'above') {
        return {
            label: step.target_type === 'speed' ? 'Too Fast' : 'High',
            classes:
                'border-rose-500/35 bg-rose-500/10 text-rose-700 dark:border-rose-400/30 dark:bg-rose-500/15 dark:text-rose-300',
        };
    }

    if (step.status === 'below') {
        return {
            label: step.target_type === 'speed' ? 'Too Slow' : 'Low',
            classes:
                'border-sky-500/35 bg-sky-500/10 text-sky-700 dark:border-sky-400/30 dark:bg-sky-500/15 dark:text-sky-300',
        };
    }

    return {
        label: 'Open',
        classes:
            'border-zinc-300/80 bg-zinc-100/80 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/80 dark:text-zinc-400',
    };
}

export function buildWorkoutStepRows(
    steps: WorkoutExecutionStep[],
    options: { usesPace: boolean; isRunning: boolean; units: UnitSystem },
): WorkoutStepRow[] {
    const { usesPace, isRunning, units } = options;
    const cadenceUnit = isRunning ? 'spm' : 'rpm';

    return steps.map((step) => {
        const phase = intensityStyle(step.intensity);
        const status = stepStatusBadge(step);
        const targetText = formatWorkoutTargetRange(
            step.target_type,
            step.target_low,
            step.target_high,
            options,
        );

        const gapText =
            isRunning &&
            isFiniteNumber(step.actual_gap_seconds_per_km) &&
            step.actual_gap_seconds_per_km > 0
                ? formatPaceFromSecondsPerKm(
                      step.actual_gap_seconds_per_km,
                      units,
                  )
                : null;

        let actualPrimary = formatSpeedOrPace(
            step.actual_avg_speed,
            usesPace,
            units,
        );
        let actualSub: string | null = gapText ? `GAP ${gapText}` : null;
        let actualToneClass = 'text-zinc-900 dark:text-zinc-100';

        if (step.target_type === 'heart_rate') {
            actualPrimary = isFiniteNumber(step.actual_avg_hr)
                ? `${Math.round(step.actual_avg_hr)} bpm`
                : '—';
            actualSub = isFiniteNumber(step.actual_max_hr)
                ? `Max ${Math.round(step.actual_max_hr)}`
                : null;
            actualToneClass = 'text-rose-700 dark:text-rose-400';
        } else if (step.target_type === 'power') {
            actualPrimary = isFiniteNumber(step.actual_avg_power)
                ? `${Math.round(step.actual_avg_power)} W`
                : '—';
            actualSub = isFiniteNumber(step.actual_max_power)
                ? `Max ${Math.round(step.actual_max_power)} W`
                : null;
            actualToneClass = 'text-violet-700 dark:text-violet-400';
        } else if (step.target_type === 'cadence') {
            actualPrimary = isFiniteNumber(step.actual_avg_cadence)
                ? `${Math.round(step.actual_avg_cadence)} ${cadenceUnit}`
                : '—';
            actualSub = null;
            actualToneClass = 'text-zinc-900 dark:text-zinc-100';
        }

        const rawIn = isFiniteNumber(step.in_target_pct)
            ? Math.max(0, Math.min(100, step.in_target_pct))
            : 0;
        const rawBelow = isFiniteNumber(step.below_target_pct)
            ? Math.max(0, Math.min(100, step.below_target_pct))
            : 0;
        const rawAbove = isFiniteNumber(step.above_target_pct)
            ? Math.max(0, Math.min(100, step.above_target_pct))
            : 0;
        const total = rawIn + rawBelow + rawAbove;
        const scale = total > 100 ? 100 / total : 1;

        const formParts: string[] = [];

        if (isFiniteNumber(step.actual_gct) && step.actual_gct > 0) {
            formParts.push(`${Math.round(step.actual_gct)} ms`);
        }

        if (
            isFiniteNumber(step.actual_stride_length) &&
            step.actual_stride_length > 0
        ) {
            formParts.push(formatStride(step.actual_stride_length, units));
        }

        if (
            formParts.length < 2 &&
            isFiniteNumber(step.actual_vertical_ratio) &&
            step.actual_vertical_ratio > 0
        ) {
            formParts.push(`${step.actual_vertical_ratio.toFixed(1)}% VR`);
        }

        const hrr = isFiniteNumber(step.hr_recovery_60s)
            ? formatHrRecovery(step.hr_recovery_60s, { windowLabel: '60s' })
            : isFiniteNumber(step.hr_recovery_30s)
              ? formatHrRecovery(step.hr_recovery_30s, { windowLabel: '30s' })
              : null;

        const plannedDurationText =
            isFiniteNumber(step.planned_duration_seconds) &&
            Math.abs(
                step.actual_duration_seconds - step.planned_duration_seconds,
            ) >= 2
                ? `/ ${formatDurationClock(step.planned_duration_seconds)}`
                : null;

        return {
            stepNumber: step.step_number,
            rowKey: `step-${step.step_number}`,
            phaseLabel: phase.label,
            phaseBadgeClass: phase.badgeClass,
            actualDurationText: formatDurationClock(
                step.actual_duration_seconds,
            ),
            plannedDurationText,
            targetText,
            actualPrimary,
            actualSub,
            actualToneClass,
            hasComplianceBar:
                step.status !== 'open' && isFiniteNumber(step.in_target_pct),
            complianceBelowPct: rawBelow * scale,
            complianceInTargetPct: rawIn * scale,
            complianceAbovePct: rawAbove * scale,
            inTargetPctText: isFiniteNumber(step.in_target_pct)
                ? `${formatNumber(step.in_target_pct, 0)}%`
                : '—',
            statusLabel: status.label,
            statusBadgeClass: status.classes,
            secondaryPaceText: formatSpeedOrPace(
                step.actual_avg_speed,
                usesPace,
                units,
            ),
            secondaryGapText: gapText ? `GAP ${gapText}` : null,
            avgHrText: isFiniteNumber(step.actual_avg_hr)
                ? String(Math.round(step.actual_avg_hr))
                : null,
            maxHrText: isFiniteNumber(step.actual_max_hr)
                ? String(Math.round(step.actual_max_hr))
                : null,
            powerText:
                isFiniteNumber(step.actual_avg_power) &&
                step.actual_avg_power > 0
                    ? `${Math.round(step.actual_avg_power)} W`
                    : '—',
            formText: formParts.length > 0 ? formParts.join(' · ') : null,
            hrr,
        };
    });
}

export function buildWorkoutTimelineItems(
    steps: WorkoutExecutionStep[],
    stepRows: WorkoutStepRow[],
): {
    items: WorkoutTimelineItem[];
    legend: Array<{ key: string; label: string; dotClass: string }>;
} {
    const totalDuration = steps.reduce(
        (acc, s) => acc + Math.max(s.actual_duration_seconds, 1),
        0,
    );
    const seen = new Map<
        string,
        { key: string; label: string; dotClass: string }
    >();

    const items = steps.map((step, idx) => {
        const row = stepRows[idx];
        const style = intensityStyle(step.intensity);

        if (!seen.has(style.label)) {
            seen.set(style.label, {
                key: style.label,
                label: style.label,
                dotClass: style.dotClass,
            });
        }

        const parts = [
            `Step #${step.step_number} (${row.phaseLabel})`,
            row.actualDurationText,
        ];

        if (row.targetText !== 'Open') {
            parts.push(`Target ${row.targetText}`);
        }

        parts.push(`Actual ${row.actualPrimary}`);

        if (row.hasComplianceBar) {
            parts.push(`${row.inTargetPctText} in target`);
        }

        return {
            stepNumber: step.step_number,
            rowKey: row.rowKey,
            durationSeconds: step.actual_duration_seconds,
            durationText: row.actualDurationText,
            showDurationLabel:
                totalDuration > 0 &&
                (step.actual_duration_seconds / totalDuration) * 100 >= 8,
            barClass: style.barClass,
            tooltip: parts.join(' · '),
        };
    });

    return { items, legend: Array.from(seen.values()) };
}

export interface WorkoutSummaryMeta {
    workoutName: string;
    description: string | null;
    plannedDurationSeconds: number | null;
    actualDurationSeconds: number | null;
    speedAlertCount: number | null;
    primaryTargetType: 'speed' | 'heart_rate' | 'power' | 'cadence' | null;
    hasOverallCompliance: boolean;
    complianceLabels: { below: string; inTarget: string; above: string };
    overallCompliance: {
        inTarget: number;
        below: number;
        above: number;
        inSeconds: number | null;
        targetedSeconds: number | null;
    };
}

export function deriveWorkoutSummary(
    activity: {
        duration_seconds: number;
        workout_meta: {
            name?: string;
            description?: string | null;
            target_label?: string | null;
            duration_seconds?: number;
            target_hr_low?: number;
            target_hr_high?: number;
        } | null;
    },
    we: {
        workout_name: string | null;
        description?: string | null;
        target_label?: string | null;
        planned_duration_seconds: number | null;
        actual_duration_seconds: number | null;
        speed_alert_count: number | null;
        primary_target_type:
            | 'speed'
            | 'heart_rate'
            | 'power'
            | 'cadence'
            | null;
        overall_in_target_pct: number | null;
        overall_below_target_pct: number | null;
        overall_above_target_pct: number | null;
        in_target_seconds: number | null;
        targeted_seconds: number | null;
        steps: WorkoutExecutionStep[];
    } | null,
): WorkoutSummaryMeta {
    const steps = we?.steps ?? [];
    let primaryTargetType: 'speed' | 'heart_rate' | 'power' | 'cadence' | null =
        we?.primary_target_type ?? null;

    if (!primaryTargetType) {
        const first = steps.find(
            (s) => s.target_type && s.target_type !== 'open',
        );

        if (
            first?.target_type === 'speed' ||
            first?.target_type === 'heart_rate' ||
            first?.target_type === 'power' ||
            first?.target_type === 'cadence'
        ) {
            primaryTargetType = first.target_type;
        } else if (
            isFiniteNumber(activity.workout_meta?.target_hr_low) ||
            isFiniteNumber(activity.workout_meta?.target_hr_high)
        ) {
            primaryTargetType = 'heart_rate';
        }
    }

    const complianceLabels =
        primaryTargetType === 'speed'
            ? { below: 'Slower', inTarget: 'In Target', above: 'Faster' }
            : primaryTargetType === 'heart_rate'
              ? {
                    below: 'Below Zone',
                    inTarget: 'In Target',
                    above: 'Above Zone',
                }
              : { below: 'Below', inTarget: 'In Target', above: 'Above' };

    return {
        workoutName:
            we?.workout_name ||
            activity.workout_meta?.name ||
            'Structured Workout',
        description:
            we?.description ||
            we?.target_label ||
            activity.workout_meta?.description ||
            activity.workout_meta?.target_label ||
            null,
        plannedDurationSeconds:
            we?.planned_duration_seconds ??
            activity.workout_meta?.duration_seconds ??
            null,
        actualDurationSeconds:
            we?.actual_duration_seconds ?? activity.duration_seconds ?? null,
        speedAlertCount:
            isFiniteNumber(we?.speed_alert_count) && we.speed_alert_count > 0
                ? Math.round(we.speed_alert_count)
                : null,
        primaryTargetType,
        hasOverallCompliance: isFiniteNumber(we?.overall_in_target_pct),
        complianceLabels,
        overallCompliance: {
            inTarget: isFiniteNumber(we?.overall_in_target_pct)
                ? Math.max(0, Math.min(100, we.overall_in_target_pct))
                : 0,
            below: isFiniteNumber(we?.overall_below_target_pct)
                ? Math.max(0, Math.min(100, we.overall_below_target_pct))
                : 0,
            above: isFiniteNumber(we?.overall_above_target_pct)
                ? Math.max(0, Math.min(100, we.overall_above_target_pct))
                : 0,
            inSeconds: isFiniteNumber(we?.in_target_seconds)
                ? we.in_target_seconds
                : null,
            targetedSeconds: isFiniteNumber(we?.targeted_seconds)
                ? we.targeted_seconds
                : null,
        },
    };
}

export function buildPlannedStepRows(
    steps: WorkoutStepMeta[],
    options: { usesPace: boolean; isRunning: boolean; units: UnitSystem },
): PlannedStepRow[] {
    return steps.map((step, idx) => {
        const phase = intensityStyle(step.intensity);
        const dtype = (step.duration_type ?? '').toLowerCase();

        let durationText = '—';

        if (!isFiniteNumber(step.duration_value)) {
            durationText = dtype.includes('open') ? 'Open' : '—';
        } else if (dtype.includes('time')) {
            durationText = formatDurationClock(step.duration_value);
        } else if (dtype.includes('dist')) {
            durationText = formatDistance(
                step.duration_value,
                options.units,
                2,
            );
        } else {
            durationText = formatNumber(step.duration_value, 0);
        }

        return {
            key: `${step.step_index}-${idx}`,
            indexLabel: idx + 1,
            phaseLabel: phase.label,
            phaseBadgeClass: phase.badgeClass,
            repeatCount:
                isFiniteNumber(step.repeat_count) && step.repeat_count > 1
                    ? step.repeat_count
                    : null,
            durationText,
            targetText: formatWorkoutTargetRange(
                step.target_type,
                step.target_low,
                step.target_high,
                options,
            ),
        };
    });
}
