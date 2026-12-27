export interface RunningPbEntry {
    id: number;
    activity_id: number;
    activity_name: string;
    achieved_at: string;
    effective_seconds: number;
    override_seconds: number | null;
    pace_seconds_per_km: number;
    avg_hr: number | null;
    is_all_time_pb: boolean;
}

export interface RunningPbRow {
    key: string;
    label: string;
    distance_meters: number;
    best: RunningPbEntry | null;
}

export interface CyclingPbEntry {
    id: number;
    activity_id: number;
    activity_name: string;
    achieved_at: string;
    effective_seconds: number;
    override_seconds: number | null;
    avg_speed: number;
    avg_hr: number | null;
    is_all_time_pb: boolean;
}

export interface CyclingPbRow {
    key: string;
    label: string;
    distance_meters: number;
    is_tt: boolean;
    best: CyclingPbEntry | null;
}

export interface PowerPbEntry {
    activity_id: number;
    activity_name: string;
    achieved_at: string;
    watts: number;
    w_per_kg: number | null;
    is_all_time_pb: boolean;
}

export interface PowerPbRow {
    seconds: number;
    label: string;
    effort_name: string;
    best: PowerPbEntry | null;
}

export interface HeadlineRecordItem {
    key:
        | 'longest_run'
        | 'longest_ride'
        | 'longest_distance'
        | 'biggest_climb'
        | 'longest_session';
    label: string;
    activity_id: number;
    activity_name: string;
    achieved_at: string;
    sport_category: string;
    effective_discipline: string | null;
    distance_meters: number;
    duration_seconds: number;
    elevation_gain: number | null;
    is_all_time_pb: boolean;
}

export interface FilterableSportOption {
    key: string;
    label: string;
    short_label: string;
    accent_hex: string;
}

export interface PersonalBestsPageProps {
    selected_year: number | null;
    selected_sport: string | null;
    available_years: number[];
    available_sports: FilterableSportOption[];
    has_any_records: boolean;
    summary: {
        running_achieved: number;
        running_total: number;
        cycling_achieved: number;
        cycling_total: number;
        power_achieved: number;
        headline_count: number;
    };
    running: {
        visible: boolean;
        board_href: string;
        distances: RunningPbRow[];
    };
    cycling: {
        visible: boolean;
        board_href: string;
        distances: CyclingPbRow[];
    };
    power: {
        visible: boolean;
        board_href: string;
        weight_kg: number | null;
        durations: PowerPbRow[];
    };
    headlines: HeadlineRecordItem[];
}
