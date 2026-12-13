import type { AnnualActivitySummaryPayload } from '@/components/charts/annualSummaryTypes';

export interface RecapTotals {
    activities: number;
    active_days: number;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
    calories: number;
    training_load: number;
}

export interface RecapYoy {
    previous_year: number;
    is_ytd_comparison: boolean;
    ytd_cutoff_date: string | null;
    has_previous_data: boolean;
    distance_pct: number | null;
    duration_pct: number | null;
    elevation_pct: number | null;
    calories_pct: number | null;
    activities_pct: number | null;
}

export interface RecapSportBreakdownItem {
    key: string;
    label: string;
    accent_hex: string;
    count: number;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
    share_pct: number;
    avg_duration_seconds: number;
    yoy_distance_pct: number | null;
    yoy_duration_pct: number | null;
}

export interface RecapActivityHighlight {
    id: number;
    name: string;
    sport_category: string;
    sport_label: string;
    accent_hex: string;
    date: string;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
}

export interface RecapHighestAltitudeActivity extends RecapActivityHighlight {
    max_elevation: number;
}

export interface RecapCaloriesActivity extends RecapActivityHighlight {
    calories: number;
}

export interface RecapBiggestWeek {
    week_start: string;
    week_end: string;
    label: string;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
    count: number;
}

export interface RecapBiggestMonth {
    month: number;
    label: string;
    short_label: string;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
    count: number;
}

export interface RecapPeaks {
    biggest_week: RecapBiggestWeek | null;
    biggest_month: RecapBiggestMonth | null;
    longest_activity: RecapActivityHighlight | null;
    longest_duration_activity: RecapActivityHighlight | null;
    biggest_climb_activity: RecapActivityHighlight | null;
    highest_altitude_activity: RecapHighestAltitudeActivity | null;
    most_calories_activity: RecapCaloriesActivity | null;
}

export interface RecapConsistency {
    longest_daily_streak: {
        days: number;
        start_date: string | null;
        end_date: string | null;
    };
    longest_weekly_streak: {
        weeks: number;
        start_week: string | null;
        end_week: string | null;
    };
    busiest_weekday: {
        day: string;
        count: number;
        share_pct: number;
    } | null;
    favorite_time_of_day: {
        bucket: string;
        label: string;
        count: number;
        share_pct: number;
    } | null;
}

export interface RecapBestEffortItem {
    id: number;
    activity_id: number;
    activity_name: string;
    sport: string;
    sport_label: string;
    accent_hex: string;
    distance_key: string;
    distance_label: string;
    distance_meters: number;
    elapsed_seconds: number;
    previous_best_seconds: number | null;
    improvement_seconds: number | null;
    achieved_at: string;
    is_all_time_pr: boolean;
}

export interface RecapRepeatedRoute {
    id: number;
    name: string;
    place_label: string | null;
    sport_category: string;
    sport_label: string;
    accent_hex: string;
    distance_meters: number;
    elevation_gain: number | null;
    visits_in_year: number;
    is_loop: boolean;
    encoded_polyline: string | null;
}

export interface RecapSegmentPrItem {
    id: number;
    segment_id: number;
    segment_name: string;
    climb_category: string | null;
    activity_id: number;
    elapsed_seconds: number;
}

export interface RecapMilestones {
    all_time_prs_count: number;
    best_efforts: RecapBestEffortItem[];
    matched_routes_completed: number;
    most_repeated_route: RecapRepeatedRoute | null;
    segment_prs_count: number;
    segment_efforts_count: number;
    segment_prs: RecapSegmentPrItem[];
}

export interface RecapWeatherExtreme {
    activity_id: number;
    activity_name: string;
    date: string;
    sport_category: string;
    accent_hex: string;
    condition: string;
    temperature_c: number | null;
    wind_speed_kmh: number | null;
    precipitation_mm: number | null;
}

export interface RecapWeather {
    sample_count: number;
    precipitation_sample_count: number;
    rainy_sessions_count: number;
    coldest_activity: RecapWeatherExtreme | null;
    hottest_activity: RecapWeatherExtreme | null;
    windiest_activity: RecapWeatherExtreme | null;
    wettest_activity: RecapWeatherExtreme | null;
}

export interface RecapHealth {
    has_data: boolean;
    avg_sleep_hours: number | null;
    avg_sleep_score: number | null;
    sleep_nights: number;
    avg_resting_hr: number | null;
    avg_hrv: number | null;
    total_steps: number;
    avg_daily_steps: number | null;
    peak_vo2_max: number | null;
    peak_vo2_max_sport: string | null;
    peak_vo2_max_date: string | null;
}

export interface RecapMonthlyBucket {
    month: number;
    label: string;
    full_label: string;
    activities: number;
    active_days: number;
    days_in_month: number;
    distance_meters: number;
    duration_seconds: number;
}

export interface RecapWeeklyBucket {
    week_index: number;
    week_start: string;
    week_end: string;
    label: string;
    month: number;
    activities: number;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number;
    training_load: number;
    calories: number;
    prev_distance_meters: number;
    prev_duration_seconds: number;
    prev_elevation_gain: number;
    prev_training_load: number;
    prev_calories: number;
    is_future: boolean;
}

export interface RecapQuarterChapter {
    quarter: number;
    label: string;
    months_label: string;
    activities: number;
    distance_meters: number;
    duration_seconds: number;
    top_sport_label: string | null;
    top_sport_accent: string | null;
    top_sport_share_pct: number;
}

export type RecapPersonaKey =
    | 'ascender'
    | 'record_breaker'
    | 'metronome'
    | 'explorer'
    | 'dawn_chaser'
    | 'night_owl'
    | 'voyager'
    | 'storm_chaser'
    | 'all_rounder'
    | 'dedicated';

export interface RecapPersona {
    key: RecapPersonaKey;
    title: string;
    accent_hex: string;
    stat_label: string;
    stat_value: string;
}

export interface RecapHourlyBucket {
    hour: number;
    label: string;
    count: number;
    duration_seconds: number;
}

export interface RecapWeekdayBucket {
    iso_day: number;
    short_label: string;
    label: string;
    count: number;
    duration_seconds: number;
    distance_meters: number;
}

export interface RecapDurationBucket {
    key: string;
    label: string;
    count: number;
    share_pct: number;
}

export interface RecapRhythm {
    hourly: RecapHourlyBucket[];
    weekdays: RecapWeekdayBucket[];
    duration_buckets: RecapDurationBucket[];
    median_duration_seconds: number | null;
    avg_duration_seconds: number | null;
    early_sessions_count: number;
    evening_sessions_count: number;
    outdoor_count: number;
    indoor_count: number;
    outdoor_pct: number;
}

export interface RecapPlaceItem {
    name: string;
    count: number;
    distance_meters: number;
    duration_seconds: number;
    top_sport_accent: string;
    first_month: string;
    last_month: string;
    months_count: number;
}

export interface RecapPlaces {
    total_places: number;
    top_places: RecapPlaceItem[];
}

export interface RecapLifetimeTotals {
    years_active: number;
    first_year: number | null;
    activities: number;
    distance_meters: number;
    duration_seconds: number;
    sports_count: number;
}

export interface RecapPerspective {
    days_in_motion: number;
    everests_climbed: number;
    marathons_covered: number;
    total_heartbeats: number;
    cycling_kwh: number;
    weeks_elapsed: number;
    days_in_scope: number;
    active_day_pct: number;
}

export interface RecapMonthlySleepBucket {
    month: number;
    avg_hours: number | null;
    deep_hours: number | null;
    light_hours: number | null;
    rem_hours: number | null;
    stage_nights: number;
    avg_score: number | null;
    nights: number;
}

export interface RecapBodyBatterySummary {
    avg_peak: number | null;
    avg_low: number | null;
    avg_drain: number | null;
    avg_sleep_charge: number | null;
    sample_days: number;
}

export interface RecapStepsSummary {
    goal_tracked_days: number;
    goal_hit_pct: number | null;
    biggest_day_steps: number | null;
    biggest_day_date: string | null;
    tier_under_8k_pct: number;
    tier_8k_10k_pct: number;
    tier_10k_15k_pct: number;
    tier_15k_plus_pct: number;
}

export interface RecapRecoveryInsights {
    has_data: boolean;
    monthly_sleep: RecapMonthlySleepBucket[];
    usual_bedtime: string | null;
    usual_wake_time: string | null;
    longest_sleep_hours: number | null;
    longest_sleep_date: string | null;
    nights_over_7h_pct: number | null;
    body_battery: RecapBodyBatterySummary;
    avg_stress: number | null;
    steps: RecapStepsSummary;
    sleep_after_late_workout_diff_minutes: number | null;
    training_day_avg_sleep_hours: number | null;
    rest_day_avg_sleep_hours: number | null;
}

export interface AnnualRecapPageProps {
    selected_year: number;
    available_years: number[];
    today: string;
    is_current_year: boolean;
    has_data: boolean;
    totals: RecapTotals;
    yoy: RecapYoy;
    sport_breakdown: RecapSportBreakdownItem[];
    peaks: RecapPeaks;
    consistency: RecapConsistency;
    milestones: RecapMilestones;
    weather: RecapWeather;
    health: RecapHealth;
    monthly: RecapMonthlyBucket[];
    weekly: RecapWeeklyBucket[];
    chapters: RecapQuarterChapter[];
    persona: RecapPersona | null;
    rhythm: RecapRhythm;
    places: RecapPlaces;
    lifetime: RecapLifetimeTotals;
    insights: RecapPerspective;
    recovery: RecapRecoveryInsights;
    annual_summary: AnnualActivitySummaryPayload;
}

export type RecapMetricKey =
    | 'distance'
    | 'duration'
    | 'elevation'
    | 'calories'
    | 'load';
