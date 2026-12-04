export interface StreamPoint {
    time: number;
    distance: number | null;
    altitude: number | null;
    speed: number | null;
    hr: number | null;
    cadence: number | null;
    power: number | null;
    grade: number | null;
    lat: number | null;
    lng: number | null;
    gap_speed?: number | null;
    stamina?: number | null;
    stamina_potential?: number | null;
    performance_condition?: number | null;
    stride_length?: number | null;
    vertical_oscillation?: number | null;
    vertical_ratio?: number | null;
    gct?: number | null;
    respiration?: number | null;
    temperature?: number | null;
    left_balance?: number | null;
    left_te?: number | null;
    right_te?: number | null;
    left_ps?: number | null;
    right_ps?: number | null;
    grit?: number | null;
    flow?: number | null;
    body_battery?: number | null;
    wrist_hr?: number | null;
    gps_altitude?: number | null;
    surface_type?: 'paved' | 'unpaved' | (string & {}) | null;
    trail_difficulty?: number | null;
    w_prime_bal_pct?: number | null;
    torque_nm?: number | null;
    flight_time_ms?: number | null;
    duty_factor_pct?: number | null;
}

export type MapColorMode =
    | 'solid'
    | 'speed'
    | 'hr'
    | 'altitude'
    | 'power'
    | 'stamina'
    | 'grit'
    | 'flow'
    | 'surface'
    | 'trail_difficulty'
    | 'wind';

export interface HighlightRange {
    startDistance: number;
    endDistance: number;
    label: string;
}

export interface RunWalkSegment {
    type: 'run' | 'walk' | 'idle' | (string & {});
    start_time: number;
    end_time: number;
    duration_seconds: number;
    distance_meters: number;
}

export interface JumpEvent {
    time: number;
    distance_meters: number;
    hang_time_seconds: number;
    peak_height_meters?: number | null;
    peak_height_estimated?: boolean | null;
    score: number;
    speed: number | null;
    lat: number | null;
    lng: number | null;
}

export interface WorkoutIntervalItem {
    index: number;
    type:
        | 'active'
        | 'rest'
        | 'warmup'
        | 'cooldown'
        | 'recovery'
        | (string & {});
    start_time: number;
    end_time: number;
    duration_seconds: number;
    elapsed_seconds?: number | null;
    distance_meters: number;
    avg_speed: number | null;
    max_speed?: number | null;
    gap_seconds_per_km?: number | null;
    avg_hr: number | null;
    max_hr?: number | null;
    avg_power?: number | null;
    max_power?: number | null;
    normalized_power?: number | null;
    avg_cadence?: number | null;
    avg_stride_length?: number | null;
    avg_vertical_oscillation?: number | null;
    avg_vertical_ratio?: number | null;
    avg_ground_contact_time?: number | null;
    elevation_gain?: number | null;
    elevation_loss?: number | null;
    start_stamina?: number | null;
    end_stamina?: number | null;
    min_stamina?: number | null;
    hr_recovery_30s?: number | null;
    hr_recovery_60s?: number | null;
}

export interface SurfaceSegmentItem {
    surface: 'paved' | 'unpaved' | (string & {});
    start_time: number;
    end_time: number;
    duration_seconds: number;
    distance_meters: number;
    avg_speed: number | null;
    max_speed?: number | null;
    avg_hr: number | null;
    max_hr?: number | null;
    avg_power?: number | null;
    avg_flow?: number | null;
    elevation_gain?: number | null;
    elevation_loss?: number | null;
    start_lat?: number | null;
    start_lng?: number | null;
    end_lat?: number | null;
    end_lng?: number | null;
}

export interface TrailSectionItem {
    index: number;
    difficulty_tier: number | null;
    start_time: number;
    end_time: number;
    duration_seconds: number;
    distance_meters: number;
    avg_speed: number | null;
    max_speed?: number | null;
    vertical_speed_mps?: number | null;
    avg_hr: number | null;
    max_hr?: number | null;
    avg_flow?: number | null;
    elevation_gain?: number | null;
    elevation_loss?: number | null;
    start_lat?: number | null;
    start_lng?: number | null;
    end_lat?: number | null;
    end_lng?: number | null;
    jump_count?: number | null;
}

export interface ActivityEventItem {
    time: number;
    type:
        | 'recovery_hr'
        | 'speed_alert'
        | 'performance_condition'
        | 'pause'
        | 'resume'
        | (string & {});
    hr?: number | null;
    value?: number | null;
    direction?: 'high' | 'low' | null;
    event_type?: string | number | null;
    threshold_speed_mps?: number | null;
}

export interface ActivityDeviceItem {
    device_index?: number | null;
    manufacturer_name?: string | null;
    device_role: string;
    product_id?: number | null;
    product_name?: string | null;
    serial_number?: string | number | null;
    software_version?: number | null;
    battery_pct?: number | null;
    battery_voltage?: number | null;
    battery_status?: string | null;
    source_type?: string | null;
    dropout_rate_pct?: number | null;
    crank_length_mm?: number | null;
    wheel_size_mm?: number | null;
    battery_start_pct?: number | null;
    battery_end_pct?: number | null;
    battery_drain_pct?: number | null;
}

export type DeviceInfoItem = ActivityDeviceItem;

export interface BrakingHotspotItem {
    time: number;
    distance?: number | null;
    lat: number | null;
    lng: number | null;
    decel_mps2: number;
    speed_before_mps?: number | null;
    speed_after_mps?: number | null;
    speed_before?: number | null;
    speed_after?: number | null;
    flow?: number | null;
}

export interface GradeBucketSplit {
    duration_seconds: number;
    distance_meters: number;
    avg_speed: number | null;
    avg_hr: number | null;
    avg_power: number | null;
    avg_flow: number | null;
    elevation_change: number | null;
}

export interface WorkoutExecutionStep {
    step_number: number;
    wkt_step_index: number | null;
    intensity:
        | 'warmup'
        | 'active'
        | 'interval'
        | 'rest'
        | 'recovery'
        | 'cooldown'
        | (string & {});
    start_time: number;
    end_time: number;
    planned_duration_seconds: number | null;
    actual_duration_seconds: number;
    distance_meters: number;
    target_type: 'speed' | 'heart_rate' | 'power' | 'cadence' | 'open' | null;
    target_low: number | null;
    target_high: number | null;
    actual_avg_speed: number | null;
    actual_max_speed: number | null;
    actual_gap_seconds_per_km: number | null;
    actual_avg_hr: number | null;
    actual_max_hr: number | null;
    actual_avg_power: number | null;
    actual_max_power: number | null;
    actual_avg_cadence: number | null;
    actual_gct: number | null;
    actual_stride_length: number | null;
    actual_vertical_ratio: number | null;
    in_target_pct: number | null;
    below_target_pct: number | null;
    above_target_pct: number | null;
    status: 'on_target' | 'above' | 'below' | 'open';
    execution_score?: number | null;
    hr_recovery_30s: number | null;
    hr_recovery_60s: number | null;
}

export interface WorkoutExecutionPayload {
    workout_name: string | null;
    description?: string | null;
    target_label?: string | null;
    planned_duration_seconds: number | null;
    actual_duration_seconds: number | null;
    execution_score?: number | null;
    primary_target_type: 'speed' | 'heart_rate' | 'power' | 'cadence' | null;
    overall_in_target_pct: number | null;
    overall_below_target_pct: number | null;
    overall_above_target_pct: number | null;
    in_target_seconds: number | null;
    targeted_seconds: number | null;
    speed_alert_count: number | null;
    steps: WorkoutExecutionStep[];
}

export interface SurfaceMixPayload {
    paved_pct: number;
    unpaved_pct: number;
    paved_distance_meters: number;
    unpaved_distance_meters: number;
}

export interface HrComparisonAudit {
    samples: number;
    mean_abs_diff_bpm: number;
    max_diff_bpm: number;
    agreement_within_5bpm_pct: number;
    primary_is_chest_strap?: boolean;
}

export interface SensorAnalyticsPayload {
    workout_execution?: WorkoutExecutionPayload | null;
    cycling?: {
        pedaling_seconds?: number | null;
        pedaling_pct?: number | null;
        coasting_pct?: number | null;
        avg_power_excl_zeros?: number | null;
        avg_cadence_excl_zeros?: number | null;
        variability_index?: number | null;
        ftp_used?: number | null;
        time_above_ftp_seconds?: number | null;
        work_above_ftp_kj?: number | null;
        surges_count?: number | null;
        w_prime_min_pct?: number | null;
        w_prime_assumed_kj?: number | null;
        avg_torque_nm?: number | null;
        max_torque_nm?: number | null;
        crank_length_mm?: number | null;
        avg_pedal_force_n?: number | null;
        quadrant_pct?: {
            q1_high_force_fast: number;
            q2_high_force_slow: number;
            q3_low_force_slow: number;
            q4_low_force_fast: number;
        } | null;
        lr_balance_low_power?: number | null;
        lr_balance_high_power?: number | null;
        lr_balance_threshold_basis?: 'ftp' | 'percentile' | null;
    } | null;
    running?: {
        avg_flight_time_ms?: number | null;
        avg_duty_factor_pct?: number | null;
        running_effectiveness?: number | null;
    } | null;
    surface?: SurfaceMixPayload | null;
    mtb?: {
        total_air_time_seconds?: number | null;
        max_jump_distance_meters?: number | null;
        max_jump_hang_seconds?: number | null;
        max_jump_height_meters?: number | null;
        jump_height_estimated?: boolean | null;
        avg_jump_score?: number | null;
        braking_hotspots?: BrakingHotspotItem[];
    } | null;
    climb_descent_split?: {
        climb?: GradeBucketSplit | null;
        flat?: GradeBucketSplit | null;
        descent?: GradeBucketSplit | null;
    } | null;
    sensor_quality?: {
        hr_strap_vs_wrist?: HrComparisonAudit | null;
        hr_strap_vs_ohr?: HrComparisonAudit | null;
        recovery_hr_events?: Array<{
            time: number;
            hr: number;
            drop_from_stop?: number | null;
        }>;
    } | null;
    physiology?: {
        vo2max_precise?: number | null;
        epoc_load?: number | null;
        lthr?: number | null;
    } | null;
}

export interface LapItem {
    lap?: number | null;
    start_time?: number | null;
    distance_meters?: number | null;
    duration_seconds?: number | null;
    elapsed_seconds?: number | null;
    avg_speed?: number | null;
    gap_seconds_per_km?: number | null;
    avg_hr?: number | null;
    max_hr?: number | null;
    avg_cadence?: number | null;
    avg_power?: number | null;
    elevation_gain?: number | null;
    elevation_loss?: number | null;
    intensity?: string | null;
    normalized_power?: number | null;
    max_power?: number | null;
    max_speed?: number | null;
    total_work?: number | null;
    calories?: number | null;
    max_cadence?: number | null;
    avg_vertical_oscillation?: number | null;
    avg_vertical_ratio?: number | null;
    avg_ground_contact_time?: number | null;
    avg_stride_length?: number | null;
    avg_respiration_rate?: number | null;
    max_respiration_rate?: number | null;
    avg_temperature?: number | null;
    left_balance?: number | null;
    grit?: number | null;
    avg_flow?: number | null;
    jump_count?: number | null;
    unpaved_pct?: number | null;
    execution_score?: number | null;
    wkt_step_index?: number | null;
    [key: string]: number | string | number[] | null | undefined;
}

export interface KmSplitItem {
    km: number;
    distance_meters: number;
    duration_seconds: number;
    avg_speed: number;
    pace_seconds_per_km: number;
    gap_seconds_per_km: number | null;
    avg_hr: number | null;
    avg_cadence: number | null;
    avg_power: number | null;
    elevation_gain: number;
    elevation_loss: number;
    avg_grade: number;
}

export interface SplitItem {
    index: number;
    label: string;
    distance_meters: number;
    duration_seconds: number;
    avg_speed: number;
    pace_seconds: number;
    gap_seconds: number | null;
    avg_hr: number | null;
    avg_cadence: number | null;
    avg_power: number | null;
    elevation_gain: number;
    elevation_loss: number;
    avg_grade: number;
}

export interface ActivityWeatherSample {
    time_offset_s: number;
    distance_m: number | null;
    lat: number;
    lng: number;
    wmo_code: number | null;
    temperature_c: number | null;
    apparent_temperature_c: number | null;
    humidity_pct: number | null;
    dew_point_c: number | null;
    wind_speed_kmh: number | null;
    wind_gusts_kmh: number | null;
    wind_direction_deg: number | null;
    wind_direction_compass: string | null;
    precipitation_mm: number | null;
    cloud_cover_pct: number | null;
    surface_pressure_hpa: number | null;
}

export interface ActivityWeatherPayload {
    provider: string;
    model_endpoint:
        | 'forecast'
        | 'historical_forecast'
        | 'archive'
        | (string & {});
    sampling_mode: 'route' | 'start_point' | (string & {});
    waypoint_count: number;
    wmo_code: number | null;
    condition: string;
    base_condition: string | null;
    icon: string;
    temperature_c: number | null;
    min_temperature_c: number | null;
    max_temperature_c: number | null;
    apparent_temperature_c: number | null;
    humidity_pct: number | null;
    dew_point_c: number | null;
    wind_speed_kmh: number | null;
    wind_gusts_kmh: number | null;
    wind_direction_deg: number | null;
    wind_direction_compass: string | null;
    precipitation_mm: number | null;
    cloud_cover_pct: number | null;
    surface_pressure_hpa: number | null;
    headwind_pct: number | null;
    crosswind_pct: number | null;
    tailwind_pct: number | null;
    avg_effective_wind_kmh: number | null;
    samples: ActivityWeatherSample[];
    fetched_at: string | null;
}

export interface WorkoutStepMeta {
    step_index: number;
    intensity: string;
    duration_type?: string | null;
    duration_value: number | null;
    repeat_count?: number | null;
    target_type?: string | null;
    target_low?: number | null;
    target_high?: number | null;
}

export interface WorkoutMeta {
    name?: string;
    description?: string | null;
    target_label?: string | null;
    duration_seconds?: number;
    target_hr_low?: number;
    target_hr_high?: number;
    steps?: WorkoutStepMeta[];
}

export interface ActivityDetail {
    id: number;
    provider: string;
    external_id: string | null;
    garmin_activity_id: number | null;
    name: string;
    activity_type_key: string;
    sport_category: string;
    sport_discipline: string | null;
    biking_discipline?: string | null;
    discipline_override: string | null;
    effective_discipline: string | null;
    is_indoor: boolean;
    started_at_local: string;
    location_name: string | null;
    start_lat: number | null;
    start_lng: number | null;
    distance_meters: number;
    duration_seconds: number;
    moving_duration_seconds: number | null;
    elapsed_duration_seconds: number | null;
    elevation_gain: number | null;
    elevation_loss: number | null;
    min_elevation: number | null;
    max_elevation: number | null;
    avg_speed: number | null;
    max_speed: number | null;
    avg_grade_adjusted_speed: number | null;
    calories: number | null;
    bmr_calories: number | null;
    sweat_loss_ml: number | null;
    water_consumed_ml?: number | null;
    calories_consumed?: number | null;
    recovery_time_hours?: number | null;
    avg_hr: number | null;
    max_hr: number | null;
    hr_max_configured: number | null;
    avg_cadence: number | null;
    max_cadence: number | null;
    avg_stride_length: number | null;
    avg_vertical_oscillation: number | null;
    avg_vertical_ratio: number | null;
    avg_ground_contact_time: number | null;
    steps: number | null;
    aerobic_te: number | null;
    anaerobic_te: number | null;
    training_load: number | null;
    training_effect_label: string | null;
    aerobic_te_message: string | null;
    anaerobic_te_message: string | null;
    body_battery_diff: number | null;
    begin_body_battery: number | null;
    end_body_battery: number | null;
    avg_power: number | null;
    max_power: number | null;
    normalized_power: number | null;
    ftp: number | null;
    threshold_power: number | null;
    tss: number | null;
    intensity_factor: number | null;
    total_work: number | null;
    left_balance: number | null;
    avg_left_torque_effectiveness: number | null;
    avg_right_torque_effectiveness: number | null;
    avg_left_pedal_smoothness: number | null;
    avg_right_pedal_smoothness: number | null;
    max_20min_power: number | null;
    power_curve: Record<string, number> | null;
    wind_enabled: boolean | null;
    grit: number | null;
    avg_flow: number | null;
    jump_count: number | null;
    unpaved_pct: number | null;
    workout_feel: number | null;
    workout_rpe: number | null;
    execution_score: number | null;
    workout_meta: WorkoutMeta | null;
    begin_stamina: number | null;
    end_stamina: number | null;
    min_stamina: number | null;
    avg_respiration_rate: number | null;
    min_respiration_rate: number | null;
    max_respiration_rate: number | null;
    avg_temperature: number | null;
    min_temperature: number | null;
    max_temperature: number | null;
    moderate_intensity_minutes: number | null;
    vigorous_intensity_minutes: number | null;
    run_duration_seconds: number | null;
    walk_duration_seconds: number | null;
    idle_duration_seconds: number | null;
    is_favorite: boolean;
    is_pr: boolean;
    is_manual: boolean;
    excluded_at: string | null;
    is_excluded: boolean;
    streams_synced_at: string | null;
}

export interface HrZoneItem {
    zone: number;
    label: string;
    min_hr: number | null;
    max_hr: number | null;
    seconds: number;
    pct: number;
}

export interface PowerZoneItem {
    zone: number;
    label: string;
    min_watts: number | null;
    max_watts: number | null;
    seconds: number;
    pct: number;
}

export interface PaceZoneBucket {
    zone: number;
    label: string;
    min_pace_sec: number | null;
    max_pace_sec: number | null;
    seconds: number;
    pct: number;
}

export interface PaceDistributionPayload {
    anchor_label: string;
    anchor_5k_seconds: number;
    anchor_source: string;
    anchor_date: string | null;
    gap_zones: PaceZoneBucket[];
    pace_zones: PaceZoneBucket[];
}

export interface EffortSummaryBlock {
    activity_score: number | null;
    rating: string | null;
    summary: string;
    week_total: number;
    week_status: string;
    week_status_detail: string;
    typical_low: number;
    typical_high: number;
}

export interface DailyEffortBar {
    date: string;
    day_label: string;
    trimp: number;
    load: number;
    is_activity_day: boolean;
}

export interface WeeklyEffortTrendPoint {
    week_start: string;
    label: string;
    trimp: number;
    load: number;
    trimp_band_low: number;
    trimp_band_high: number;
    load_band_low: number;
    load_band_high: number;
    is_current_week: boolean;
}

export interface WeekActivityEffortRow {
    id: number;
    name: string;
    sport_category: string;
    effective_discipline: string | null;
    started_at_local: string;
    duration_seconds: number;
    trimp: number | null;
    load: number | null;
    is_current: boolean;
}

export interface EffortContextPayload {
    week_start: string;
    week_end: string;
    week_label: string;
    trimp: EffortSummaryBlock;
    garmin_load: EffortSummaryBlock;
    daily_bars: DailyEffortBar[];
    twelve_week_trend: WeeklyEffortTrendPoint[];
    week_activities: WeekActivityEffortRow[];
}

export interface ActivityStreamPayload {
    series: StreamPoint[];
    polyline: [number, number][];
    laps: LapItem[];
    km_splits: KmSplitItem[];
    run_walk_segments: RunWalkSegment[];
    jumps: JumpEvent[];
    workout_intervals?: WorkoutIntervalItem[];
    surface_segments?: SurfaceSegmentItem[];
    trail_sections?: TrailSectionItem[];
    events?: ActivityEventItem[];
    devices?: ActivityDeviceItem[];
}

export interface ActivityBestEffortItem {
    id: number;
    sport: string;
    distance_key: string;
    label: string;
    distance_meters: number;
    elapsed_seconds: number;
    effective_seconds: number;
    moving_seconds: number | null;
    start_offset_seconds: number | null;
    avg_hr: number | null;
    elevation_delta: number | null;
    start_distance_meters: number | null;
    end_distance_meters: number | null;
    all_time_rank: number | null;
    pr_activity_id: number | null;
    pr_seconds: number | null;
    source: string;
    override_seconds: number | null;
    is_excluded: boolean;
}

export type DecouplingMetric = 'power' | 'gap' | 'speed';

export type DecouplingRating = 'well_coupled' | 'moderate_drift' | 'high_drift';

export type PacingStrategy = 'negative_split' | 'even_split' | 'positive_split';

export interface ActivityDerivedMetricsPayload {
    decoupling_pct: number | null;
    decoupling_metric: DecouplingMetric | null;
    decoupling_rating: DecouplingRating | null;
    efficiency_factor: number | null;
    first_half_ef: number | null;
    second_half_ef: number | null;
    pacing_strategy: PacingStrategy | null;
    split_ratio: number | null;
    pace_cv_pct: number | null;
    hr_low_pct: number | null;
    hr_moderate_pct: number | null;
    hr_high_pct: number | null;
    sensor_analytics?: SensorAnalyticsPayload | null;
    computed_at: string;
}
