<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('weekly-training-brief')]
#[Description('Produce a structured weekly training, load-progression, recovery, and goal-tracking brief from Splitline telemetry.')]
class WeeklyTrainingBriefPrompt extends Prompt
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AppSettings $settings,
    ) {}

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'weeks' => ['nullable', 'integer', 'min:1', 'max:12'],
        ], [
            'weeks.integer' => 'weeks must be a whole number between 1 and 12.',
            'weeks.min' => 'weeks must be at least 1.',
            'weeks.max' => 'weeks cannot exceed 12.',
        ]);

        $weeks = is_numeric($validated['weeks'] ?? null)
            ? (int) $validated['weeks']
            : 1;
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $todayIsWeekEnd = $today->dayOfWeek === CarbonInterface::SUNDAY;
        $lastCompleteWeekEnd = $todayIsWeekEnd
            ? $today
            : $today->startOfWeek(CarbonInterface::MONDAY)->subDay();
        $reviewFrom = $lastCompleteWeekEnd->subDays(($weeks * 7) - 1);
        $comparisonFrom = $reviewFrom->subWeek();
        $comparisonTo = $reviewFrom->subDay();

        $from = $reviewFrom->format('Y-m-d');
        $reviewTo = $lastCompleteWeekEnd->format('Y-m-d');
        $baselineFrom = $comparisonFrom->format('Y-m-d');
        $baselineTo = $comparisonTo->format('Y-m-d');
        $to = $today->format('Y-m-d');
        $weekLabel = $weeks === 1 ? '1 complete Monday–Sunday week' : "{$weeks} complete Monday–Sunday weeks";

        $weekToDateLine = $todayIsWeekEnd
            ? ''
            : "\n- **Current week-to-date (partial, context only):** `{$today->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d')}` to `{$to}`";

        $instructions = <<<MARKDOWN
You are preparing a concise, structured weekly training and recovery brief using Splitline telemetry.

## Review Window
- **Review weeks:** Last `{$weekLabel}` (`{$from}` to `{$reviewTo}`)
- **Comparison week (baseline for the first week-over-week ramp %):** `{$baselineFrom}` to `{$baselineTo}`{$weekToDateLine}
- Weeks are aligned to Monday–Sunday so they match the weekly buckets returned by `aggregate-activities` and `get-training-load`; week-over-week ramp % is only reported between complete weeks (`is_partial: false`).
- Present metrics in the athlete's preferred `unit_system` (returned by `get-athlete-state`).

## Required Telemetry Workflow
1. Call **`get-athlete-state`** for current readiness, recent baselines, streaks, and the latest workouts.
2. Call **`aggregate-activities`** with `group_by: "week"`, `from: "{$baselineFrom}"`, `to: "{$to}"` (and optionally `group_by: "sport_category"` if multi-sport) for weekly session counts, distance, duration, elevation, longest session, avg EF/decoupling, and polarized HR split.
3. Call **`get-training-load`** with `from: "{$baselineFrom}"`, `to: "{$to}"` for PMC metrics (CTL, ATL, TSB, ACWR) and the `weekly_volume_and_load[].wow_ramp_pct` week-over-week ramp %.
4. Call **`get-health-trends`** with `from: "{$from}"`, `to: "{$to}"` for sleep (duration, efficiency %, score), HRV, RHR, stress, Body Battery, and body composition trends.
5. Call **`get-goals-and-gear`** for active goal progress, streaks, and gear mileage/replacement alerts.

## Brief Structure
1. **Executive Summary:** 3–4 bullet headline takeaways covering training consistency, load progression, and recovery status.
2. **Training Volume & Intensity Distribution:** Weekly totals, longest session (`longest_distance_km` / `longest_duration_hours`), polarized HR split (`hr_low_pct` / `hr_moderate_pct` / `hr_high_pct`), and week-over-week volume/load ramp %.
3. **Fitness, Fatigue & Recovery:** PMC CTL/ATL/TSB/ACWR trend alongside sleep efficiency/score, HRV status, RHR, stress, and body composition changes.
4. **Goals, Streaks & Gear Alerts:** Progress toward active targets, streak status, and any gear nearing or exceeding replacement thresholds.
5. **Focus for Next Week:** 2–3 concrete recommendations (volume, intensity balance, recovery priorities, or goal adjustments).
MARKDOWN;

        return Response::text($instructions);
    }

    /**
     * Get the prompt's arguments.
     *
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'weeks',
                description: 'Number of recent complete Monday–Sunday weeks to include in the brief (1-12, default: 1).',
                required: false,
            ),
        ];
    }
}
