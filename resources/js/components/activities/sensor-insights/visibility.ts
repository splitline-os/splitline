import { isFiniteNumber } from '@/lib/units';
import type {
    ActivityDetail,
    ActivityDeviceItem,
    ActivityEventItem,
    HrComparisonAudit,
    SensorAnalyticsPayload,
} from '@/types/activity';

export interface SensorInsightsVisibility {
    cycling: boolean;
    running: boolean;
    mtbOrSurface: boolean;
    terrain: boolean;
    physiology: boolean;
    sensorQuality: boolean;
    any: boolean;
}

export function resolveHrComparisonAudit(
    sa: SensorAnalyticsPayload | null | undefined,
): HrComparisonAudit | null {
    return (
        sa?.sensor_quality?.hr_strap_vs_wrist ??
        sa?.sensor_quality?.hr_strap_vs_ohr ??
        null
    );
}

export function detectVisibleSensorSections(params: {
    activity: ActivityDetail;
    sensorAnalytics?: SensorAnalyticsPayload | null;
    devices?: ActivityDeviceItem[];
    events?: ActivityEventItem[];
}): SensorInsightsVisibility {
    const sa = params.sensorAnalytics ?? null;
    const c = sa?.cycling;
    const cycling = Boolean(
        c &&
        (isFiniteNumber(c.pedaling_pct) ||
            isFiniteNumber(c.coasting_pct) ||
            isFiniteNumber(c.avg_power_excl_zeros) ||
            isFiniteNumber(c.avg_cadence_excl_zeros) ||
            isFiniteNumber(c.variability_index) ||
            isFiniteNumber(c.time_above_ftp_seconds) ||
            isFiniteNumber(c.work_above_ftp_kj) ||
            isFiniteNumber(c.surges_count) ||
            isFiniteNumber(c.w_prime_min_pct) ||
            isFiniteNumber(c.avg_torque_nm) ||
            isFiniteNumber(c.max_torque_nm) ||
            isFiniteNumber(c.avg_pedal_force_n) ||
            Boolean(c.quadrant_pct) ||
            isFiniteNumber(c.lr_balance_low_power) ||
            isFiniteNumber(c.lr_balance_high_power)),
    );

    const r = sa?.running;
    const running = Boolean(
        r &&
        (isFiniteNumber(r.avg_flight_time_ms) ||
            isFiniteNumber(r.avg_duty_factor_pct) ||
            isFiniteNumber(r.running_effectiveness)),
    );

    const m = sa?.mtb;
    const hasMtb = Boolean(
        m &&
        ((isFiniteNumber(m.max_jump_distance_meters) &&
            m.max_jump_distance_meters > 0) ||
            (isFiniteNumber(m.max_jump_hang_seconds) &&
                m.max_jump_hang_seconds > 0) ||
            (isFiniteNumber(m.max_jump_height_meters) &&
                m.max_jump_height_meters > 0) ||
            (isFiniteNumber(m.total_air_time_seconds) &&
                m.total_air_time_seconds > 0) ||
            (isFiniteNumber(m.avg_jump_score) && m.avg_jump_score > 0) ||
            (m.braking_hotspots?.length ?? 0) > 0),
    );
    const mtbOrSurface = hasMtb || Boolean(sa?.surface);

    const split = sa?.climb_descent_split;
    const terrain = Boolean(
        split &&
        ((split.climb?.duration_seconds ?? 0) > 0 ||
            (split.descent?.duration_seconds ?? 0) > 0),
    );

    const hasRecoveryHrEvents =
        (sa?.sensor_quality?.recovery_hr_events?.length ?? 0) > 0 ||
        (params.events ?? []).some(
            (ev) => ev.type === 'recovery_hr' && isFiniteNumber(ev.hr),
        );
    const p = sa?.physiology;
    const physiology =
        (isFiniteNumber(params.activity.recovery_time_hours) &&
            params.activity.recovery_time_hours > 0) ||
        isFiniteNumber(p?.vo2max_precise) ||
        isFiniteNumber(p?.epoc_load) ||
        isFiniteNumber(p?.lthr) ||
        hasRecoveryHrEvents;

    const sensorQuality =
        resolveHrComparisonAudit(sa) !== null ||
        (params.devices?.length ?? 0) > 0;

    return {
        cycling,
        running,
        mtbOrSurface,
        terrain,
        physiology,
        sensorQuality,
        any:
            cycling ||
            running ||
            mtbOrSurface ||
            terrain ||
            physiology ||
            sensorQuality,
    };
}

export function hasVisibleSensorInsights(params: {
    activity: ActivityDetail;
    sensorAnalytics?: SensorAnalyticsPayload | null;
    devices?: ActivityDeviceItem[];
    events?: ActivityEventItem[];
}): boolean {
    return detectVisibleSensorSections(params).any;
}
