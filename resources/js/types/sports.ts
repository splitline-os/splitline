export type MetricMode = 'pace' | 'speed' | 'pace_100m' | 'duration';

export interface AvailableSportOption {
    key: string;
    label: string;
    short_label: string;
    accent_hex: string;
}

export interface SportFilterOption extends AvailableSportOption {
    count: number;
}
