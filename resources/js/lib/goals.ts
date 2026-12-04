import { formatNumber } from '@/lib/format';
import {
    distanceFromMeters,
    distanceUnit,
    elevationFromMeters,
    elevationUnit,
    type UnitSystem,
} from '@/lib/units';

export interface FormattableGoal {
    metric?: string;
    unit: string;
    current_value?: number;
    target_value?: number;
    expected_pct?: number;
    pct?: number;
    delta?: number;
    pace_status?: string;
    pace_label: string;
}

export function goalPaceBadgeClass(status: string): string {
    if (status === 'completed' || status === 'ahead') {
        return 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300';
    }

    if (status === 'on_track') {
        return 'bg-sky-500/15 text-sky-700 dark:text-sky-300';
    }

    return 'bg-amber-500/15 text-amber-700 dark:text-amber-300';
}

export function goalUnit(
    goal: Pick<FormattableGoal, 'metric' | 'unit'>,
    units: UnitSystem,
): string {
    if (goal.metric === 'distance_km' || goal.unit === 'km') {
        return distanceUnit(units);
    }

    if (goal.metric === 'elevation_m' || goal.unit === 'm') {
        return elevationUnit(units);
    }

    if (goal.metric === 'duration_hours') {
        return 'h';
    }

    if (goal.metric === 'activity_count') {
        return 'sessions';
    }

    return goal.unit;
}

export function formatGoalValue(
    value: number,
    metric: string,
    units: UnitSystem,
): string {
    const isImperial = units === 'imperial';

    if (metric === 'distance_km' || metric === 'km') {
        const converted = isImperial
            ? distanceFromMeters(value * 1000, units)
            : value;

        return Number.isInteger(converted)
            ? formatNumber(converted, 0)
            : formatNumber(converted, 1);
    }

    if (metric === 'elevation_m' || metric === 'm') {
        const converted = isImperial
            ? elevationFromMeters(value, units)
            : value;

        return formatNumber(Math.round(converted), 0);
    }

    if (metric === 'activity_count') {
        return formatNumber(Math.round(value), 0);
    }

    return Number.isInteger(value)
        ? formatNumber(value, 0)
        : formatNumber(value, 1);
}

export function formatGoalPaceLabel(
    goal: FormattableGoal,
    units: UnitSystem,
): string {
    const isDistance = goal.metric === 'distance_km' || goal.unit === 'km';
    const isElevation = goal.metric === 'elevation_m' || goal.unit === 'm';

    if (units !== 'imperial' || (!isDistance && !isElevation)) {
        return goal.pace_label;
    }

    if (goal.pace_status !== undefined) {
        if (
            goal.pace_status === 'completed' ||
            goal.pace_status === 'on_track'
        ) {
            return goal.pace_label;
        }
    } else if (goal.pct !== undefined && goal.pct >= 100) {
        return goal.pace_label;
    }

    if (goal.pace_label === 'On pace') {
        return goal.pace_label;
    }

    let rawDelta: number | null = null;
    let isAhead = goal.pace_status === 'ahead';

    if (typeof goal.delta === 'number' && Number.isFinite(goal.delta)) {
        rawDelta = Math.abs(goal.delta);

        if (goal.pace_status === undefined) {
            isAhead = goal.delta >= 0;
        }
    } else {
        const match = /([0-9]+(?:,[0-9]{3})*(?:\.[0-9]+)?)\s*(?:km|m)\b/i.exec(
            goal.pace_label,
        );

        if (match) {
            rawDelta = Number(match[1].replace(/,/g, ''));

            if (goal.pace_status === undefined) {
                isAhead = /\bahead\b|\+/i.test(goal.pace_label);
            }
        } else if (
            goal.target_value !== undefined &&
            goal.expected_pct !== undefined &&
            goal.current_value !== undefined
        ) {
            const expectedValue = (goal.target_value * goal.expected_pct) / 100;
            rawDelta = Math.abs(goal.current_value - expectedValue);

            if (goal.pace_status === undefined) {
                isAhead = goal.current_value >= expectedValue;
            }
        }
    }

    if (rawDelta === null || !Number.isFinite(rawDelta)) {
        return goal.pace_label;
    }

    const formattedDelta = isDistance
        ? formatNumber(distanceFromMeters(rawDelta * 1000, units), 1)
        : formatNumber(Math.round(elevationFromMeters(rawDelta, units)), 0);
    const unit = goalUnit(goal, units);

    if (isAhead) {
        return `On track · +${formattedDelta} ${unit} ahead`;
    }

    return `Behind · ${formattedDelta} ${unit} behind`;
}
