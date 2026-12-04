import type {
    DecouplingMetric,
    DecouplingRating,
    PacingStrategy,
} from '@/types/activity';
import type { SportFilterOption } from '@/types/sports';

export type ComparisonAlignMode = 'distance' | 'time' | 'effort';

export type ComparisonEfficiencyBasis = DecouplingMetric;

export type ComparisonPowerEfMetric = 'np' | 'avg';

export interface ComparisonWeather {
    condition: string;
    icon: string;
    temperature_c: number | null;
    apparent_temperature_c: number | null;
    humidity_pct: number | null;
    wind_speed_kmh: number | null;
    headwind_pct: number | null;
    tailwind_pct: number | null;
    avg_effective_wind_kmh: number | null;
}

export interface ComparisonDeltas {
    duration_delta_s: number | null;
    moving_duration_delta_s: number | null;
    distance_delta_m: number | null;
    elevation_gain_delta_m: number | null;
    speed_delta: number | null;
    gap_speed_delta: number | null;
    hr_delta: number | null;
    max_hr_delta: number | null;
    power_delta: number | null;
    normalized_power_delta: number | null;
    cadence_delta: number | null;
    training_load_delta: number | null;
    tss_delta: number | null;
    calories_delta: number | null;
    efficiency_factor_delta: number | null;
    decoupling_pct_delta: number | null;
    temp_delta_c: number | null;
    wind_delta_kmh: number | null;
    effective_wind_delta_kmh: number | null;
}

export interface ComparisonActivity {
    id: number;
    name: string;
    started_at_local: string;
    sport_category: string;
    effective_discipline: string | null;
    is_indoor: boolean;
    location_name: string | null;
    distance_meters: number;
    duration_seconds: number;
    moving_duration_seconds: number | null;
    elevation_gain: number | null;
    avg_speed: number | null;
    avg_grade_adjusted_speed: number | null;
    avg_hr: number | null;
    max_hr: number | null;
    avg_power: number | null;
    normalized_power: number | null;
    avg_cadence: number | null;
    training_load: number | null;
    tss: number | null;
    calories: number | null;
    efficiency_factor: number | null;
    efficiency_basis: ComparisonEfficiencyBasis | null;
    power_ef_metric: ComparisonPowerEfMetric | null;
    decoupling_pct: number | null;
    decoupling_metric: DecouplingMetric | null;
    decoupling_rating: DecouplingRating | null;
    pacing_strategy: PacingStrategy | null;
    has_streams: boolean;
    is_baseline: boolean;
    weather: ComparisonWeather | null;
    deltas: ComparisonDeltas | null;
}

export interface MatchedEffortSummary {
    distance_key: string;
    label: string;
    effective_seconds: number;
    avg_hr: number | null;
    rank: number | null;
}

export interface ComparisonCandidate {
    id: number;
    name: string;
    started_at_local: string;
    sport_category: string;
    effective_discipline: string | null;
    is_indoor: boolean;
    location_name: string | null;
    distance_meters: number;
    duration_seconds: number;
    avg_speed: number | null;
    avg_hr: number | null;
    has_streams: boolean;
    is_favorite: boolean;
    is_pr: boolean;
    elevation_gain: number | null;
    avg_power: number | null;
    matched_effort: MatchedEffortSummary | null;
    same_route: boolean;
    suggestion_tag: string | null;
}

export interface CandidateFilterEffortOption {
    key: string;
    label: string;
    distance_meters: number;
    count: number;
}

export type CandidateFilterSportOption = Pick<
    SportFilterOption,
    'key' | 'label' | 'count'
>;

export interface CandidateFilterOptions {
    available_years: number[];
    available_efforts: CandidateFilterEffortOption[];
    available_sports: CandidateFilterSportOption[];
    baseline_route_cluster_id: number | null;
    baseline_route_cluster_name: string | null;
    baseline_route_attempt_count: number;
    baseline_route_remaining_count: number;
    baseline_effort_keys: string[];
    total_matching_sport: number;
}

export interface CandidateSearchFacets {
    available_years: number[];
    available_efforts: CandidateFilterEffortOption[];
    baseline_route_remaining_count: number;
}

export interface CandidateSuggestionGroup {
    key: string;
    title: string;
    subtitle: string;
    effort_key: string | null;
    effort_label: string | null;
    items: ComparisonCandidate[];
}

export interface CandidateSearchResponse {
    data: ComparisonCandidate[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        has_more: boolean;
    };
    facets: CandidateSearchFacets;
}

export interface SharedEffortOption {
    key: string;
    label: string;
    distance_meters: number;
    can_slice: boolean;
}

export interface ActiveEffortEntry {
    activity_id: number;
    effective_seconds: number;
    elapsed_seconds: number;
    has_override: boolean;
    stream_elapsed_seconds: number | null;
    avg_speed_mps: number | null;
    avg_hr: number | null;
    efficiency_factor: number | null;
    elevation_delta: number | null;
    start_distance_meters: number | null;
    end_distance_meters: number | null;
    delta_seconds: number | null;
    hr_delta: number | null;
    efficiency_factor_delta: number | null;
}

export interface ActiveEffortSummary {
    key: string;
    label: string;
    distance_meters: number;
    can_align_streams: boolean;
    entries: ActiveEffortEntry[];
}

export interface AlignedSeriesSummary {
    final_time_delta_seconds: number | null;
    final_distance_delta_meters: number | null;
}

export interface AlignedTelemetrySeries {
    activity_id: number;
    is_baseline: boolean;
    has_stream: boolean;
    elapsed_seconds: Array<number | null>;
    distance_meters: Array<number | null>;
    time_delta_seconds: Array<number | null>;
    distance_delta_meters: Array<number | null>;
    speed: Array<number | null>;
    gap_speed: Array<number | null>;
    hr: Array<number | null>;
    power: Array<number | null>;
    altitude: Array<number | null>;
    cadence: Array<number | null>;
    summary: AlignedSeriesSummary;
}

export interface AlignedTelemetryPayload {
    mode: ComparisonAlignMode;
    can_align_distance: boolean;
    axis_max: number;
    bins: number[];
    has_speed: boolean;
    has_gap: boolean;
    has_hr: boolean;
    has_power: boolean;
    has_altitude: boolean;
    has_cadence: boolean;
    series: AlignedTelemetrySeries[];
}

export interface AlignedSplitEntry {
    activity_id: number;
    distance_meters: number | null;
    duration_seconds: number | null;
    avg_speed: number | null;
    pace_seconds_per_km: number | null;
    gap_seconds_per_km: number | null;
    avg_hr: number | null;
    avg_power: number | null;
    elevation_gain: number | null;
    elevation_loss: number | null;
    elevation_delta: number | null;
    time_delta_seconds: number | null;
    /** `duration` compares full split times; `pace` compares pace per split length (partial splits). */
    time_delta_basis: 'duration' | 'pace' | null;
    hr_delta: number | null;
    is_partial: boolean;
}

export type ComparisonSplitUnit = 'km' | 'mi';

export interface AlignedSplitRow {
    split_index: number;
    label: string;
    entries: AlignedSplitEntry[];
}

export type ComparisonFallbackReason =
    | 'missing_distance_stream'
    | 'missing_time_stream'
    | 'missing_streams'
    | 'missing_shared_effort'
    | 'missing_effort_window'
    | 'partial_effort_window';

export interface ActivityCompareProps {
    align: ComparisonAlignMode;
    requested_align: ComparisonAlignMode;
    requested_effort: string | null;
    fallback_reason: ComparisonFallbackReason | null;
    selected_ids: number[];
    activities: ComparisonActivity[];
    candidates: ComparisonCandidate[];
    filter_options: CandidateFilterOptions;
    suggestions: CandidateSuggestionGroup[];
    shared_efforts: SharedEffortOption[];
    active_effort: ActiveEffortSummary | null;
    aligned: AlignedTelemetryPayload;
    split_unit: ComparisonSplitUnit;
    splits: AlignedSplitRow[];
}
