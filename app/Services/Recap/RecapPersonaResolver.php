<?php

namespace App\Services\Recap;

/**
 * @phpstan-type RecapPersonaPayload array{
 *     key: 'ascender'|'record_breaker'|'metronome'|'explorer'|'dawn_chaser'|'night_owl'|'voyager'|'storm_chaser'|'all_rounder'|'dedicated',
 *     title: string,
 *     accent_hex: string,
 *     stat_label: string,
 *     stat_value: string
 * }
 */
class RecapPersonaResolver
{
    /**
     * @param  array{everests_climbed: float, marathons_covered: float, active_day_pct: float}  $insights
     * @param  array{all_time_prs_count: int, segment_prs_count: int}  $milestones
     * @param  array{longest_daily_streak: array{days: int}, longest_weekly_streak: array{weeks: int}}  $consistency
     * @param  array{total_places: int}  $places
     * @param  array{early_sessions_count: int, evening_sessions_count: int, avg_duration_seconds: ?float}  $rhythm
     * @param  array{sample_count: int, rainy_sessions_count: int}  $weather
     * @param  list<array{share_pct: float, accent_hex: string}>  $sports
     * @return ?RecapPersonaPayload
     */
    public function resolve(
        int $totalActivities,
        float $totalDistance,
        float $totalElevation,
        array $insights,
        array $milestones,
        array $consistency,
        array $places,
        array $rhythm,
        array $weather,
        array $sports,
    ): ?array {
        if ($totalActivities === 0) {
            return null;
        }

        $elevationPerKm = $totalDistance > 0.0 ? ($totalElevation / ($totalDistance / 1000.0)) : 0.0;

        if ($totalElevation >= 25000.0 || ($totalElevation >= 5000.0 && $elevationPerKm >= 20.0)) {
            return [
                'key' => 'ascender',
                'title' => 'Ascender',
                'accent_hex' => '#f59e0b',
                'stat_label' => 'Everests climbed',
                'stat_value' => sprintf('%.1f×', $insights['everests_climbed']),
            ];
        }

        if (
            $milestones['all_time_prs_count'] >= 4
            || ($milestones['all_time_prs_count'] >= 2 && $milestones['segment_prs_count'] >= 3)
        ) {
            return [
                'key' => 'record_breaker',
                'title' => 'Record Breaker',
                'accent_hex' => '#f43f5e',
                'stat_label' => 'All-time PRs',
                'stat_value' => (string) $milestones['all_time_prs_count'],
            ];
        }

        $dailyStreak = $consistency['longest_daily_streak']['days'];
        $weeklyStreak = $consistency['longest_weekly_streak']['weeks'];

        if (
            $dailyStreak >= 14
            || $weeklyStreak >= 20
            || ($insights['active_day_pct'] >= 50.0 && $totalActivities >= 30)
        ) {
            if ($weeklyStreak >= 20) {
                $statLabel = 'Weekly streak';
                $statValue = $weeklyStreak.' wks';
            } elseif ($dailyStreak >= 14) {
                $statLabel = 'Daily streak';
                $statValue = $dailyStreak.' days';
            } else {
                $statLabel = 'Active days';
                $statValue = sprintf('%.0f%%', $insights['active_day_pct']);
            }

            return [
                'key' => 'metronome',
                'title' => 'Metronome',
                'accent_hex' => '#10b981',
                'stat_label' => $statLabel,
                'stat_value' => $statValue,
            ];
        }

        if ($places['total_places'] >= 8) {
            return [
                'key' => 'explorer',
                'title' => 'Explorer',
                'accent_hex' => '#06b6d4',
                'stat_label' => 'Training locations',
                'stat_value' => (string) $places['total_places'],
            ];
        }

        $earlyShare = $rhythm['early_sessions_count'] / $totalActivities;

        if ($totalActivities >= 5 && $earlyShare >= 0.4) {
            return [
                'key' => 'dawn_chaser',
                'title' => 'Dawn Chaser',
                'accent_hex' => '#fb923c',
                'stat_label' => 'Starts 04:00-07:00',
                'stat_value' => sprintf('%.0f%%', $earlyShare * 100.0),
            ];
        }

        $eveningShare = $rhythm['evening_sessions_count'] / $totalActivities;

        if ($totalActivities >= 5 && $eveningShare >= 0.35) {
            return [
                'key' => 'night_owl',
                'title' => 'Night Owl',
                'accent_hex' => '#6366f1',
                'stat_label' => 'Starts after 19:00',
                'stat_value' => sprintf('%.0f%%', $eveningShare * 100.0),
            ];
        }

        $avgDuration = $rhythm['avg_duration_seconds'] ?? 0.0;

        if ($avgDuration >= 4500.0 || $insights['marathons_covered'] >= 25.0) {
            $useMarathons = $insights['marathons_covered'] >= 25.0;

            return [
                'key' => 'voyager',
                'title' => 'Voyager',
                'accent_hex' => '#3b82f6',
                'stat_label' => $useMarathons ? 'Marathons covered' : 'Avg session',
                'stat_value' => $useMarathons
                    ? sprintf('%.1f×', $insights['marathons_covered'])
                    : sprintf('%d min', (int) round($avgDuration / 60.0)),
            ];
        }

        if (
            $weather['sample_count'] >= 5
            && ($weather['rainy_sessions_count'] >= 10 || ($weather['rainy_sessions_count'] / $weather['sample_count']) >= 0.25)
        ) {
            return [
                'key' => 'storm_chaser',
                'title' => 'Storm Chaser',
                'accent_hex' => '#0ea5e9',
                'stat_label' => 'Rainy sessions',
                'stat_value' => (string) $weather['rainy_sessions_count'],
            ];
        }

        if (count($sports) >= 3 && $sports[0]['share_pct'] <= 65.0) {
            return [
                'key' => 'all_rounder',
                'title' => 'All-Rounder',
                'accent_hex' => '#a855f7',
                'stat_label' => 'Sports',
                'stat_value' => (string) count($sports),
            ];
        }

        return [
            'key' => 'dedicated',
            'title' => 'Steady Trainer',
            'accent_hex' => $sports[0]['accent_hex'] ?? '#10b981',
            'stat_label' => 'Sessions logged',
            'stat_value' => (string) $totalActivities,
        ];
    }
}
