<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Support\AppSettings;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Closure;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Completions\CompletionResponse;
use Laravel\Mcp\Server\Contracts\Completable;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('build-race-plan')]
#[Description('Assess race readiness and build a periodized training, taper, and weight-scaled fueling/hydration plan using athlete profile, 8-week volume, training load projections, best efforts, and 30-day health trends.')]
class BuildRacePlanPrompt extends Prompt implements Completable
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly SportRegistry $sports,
        private readonly AppSettings $settings,
    ) {}

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'race_date' => ['required', 'date_format:Y-m-d'],
            'distance' => ['required', 'string', 'max:80'],
            'sport' => [
                'nullable',
                'string',
                'max:64',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $enduranceSports = $this->enduranceSportKeys();

                    if (! in_array($this->sports->normalizeKey($value), $enduranceSports, true)) {
                        $valid = implode(', ', $enduranceSports);
                        $fail("Unknown endurance sport '{$value}'. Valid values: {$valid}.");
                    }
                },
            ],
            'goal_time' => ['nullable', 'string', 'max:40'],
        ], [
            'race_date.required' => 'race_date is required in YYYY-MM-DD format.',
            'race_date.date_format' => 'race_date must be a valid YYYY-MM-DD date.',
            'distance.required' => 'distance is required (for example, "Half Marathon", "10K", or "100km gravel").',
        ]);

        /** @var string $raceDate */
        $raceDate = $validated['race_date'];
        /** @var string $distance */
        $distance = trim($validated['distance']);
        $rawSport = is_string($validated['sport'] ?? null) && trim($validated['sport']) !== ''
            ? $validated['sport']
            : 'running';
        $sport = $this->sports->normalizeKey($rawSport);
        $goalTime = is_string($validated['goal_time'] ?? null) && trim($validated['goal_time']) !== ''
            ? trim($validated['goal_time'])
            : null;

        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $race = CarbonImmutable::createFromFormat('!Y-m-d', $raceDate, $timezone);
        $daysRemaining = (int) $today->diffInDays($race, false);
        $eightWeeksFrom = $today->subDays(55)->format('Y-m-d');
        $thirtyDaysFrom = $today->subDays(29)->format('Y-m-d');
        $todayStr = $today->format('Y-m-d');

        if ($daysRemaining > 0) {
            $wholeWeeks = intdiv($daysRemaining, 7);
            $extraDays = $daysRemaining % 7;
            $exactWeeks = round($daysRemaining / 7, 1);
            $timelineSummary = "`{$wholeWeeks} weeks, {$extraDays} days` ({$daysRemaining} days / {$exactWeeks} weeks from `{$todayStr}` to `{$raceDate}`)";
        } elseif ($daysRemaining === 0) {
            $timelineSummary = "Race day is today (`{$todayStr}`) — focus on race-day execution, pacing, and fueling.";
        } else {
            $timelineSummary = "`{$raceDate}` is in the past relative to `{$todayStr}` — confirm whether the user meant a future date or a post-race review.";
        }

        $goalLine = $goalTime !== null
            ? "- **Goal time:** `{$goalTime}`"
            : '- **Goal time:** Not specified (assess both completion readiness and realistic performance targets from recent best efforts).';

        $instructions = <<<MARKDOWN
You are coaching an endurance athlete to assess race readiness and build a periodized training, taper, and fueling/hydration plan grounded in Splitline telemetry.

## Target Race Parameters
- **Sport:** `{$sport}`
- **Distance / Event:** {$distance}
- **Race date:** `{$raceDate}`
- **Exact time remaining:** {$timelineSummary}
{$goalLine}

## Required Telemetry Workflow
1. Read **`splitline://athlete/profile`** to inspect per-sport HR zones and LTHR, latest VO2 max, latest body composition (weight, body fat %, muscle mass), and recent outdoor average `sweat_loss_ml_per_hour`.
2. Call **`aggregate-activities`** with `group_by: "week"`, `sport: "{$sport}"`, `from: "{$eightWeeksFrom}"`, `to: "{$todayStr}"` to inspect 8-week weekly volume, **`longest_distance_km`**, **`longest_duration_hours`**, avg EF/decoupling, and **`polarized_hr_split`**.
3. Call **`get-training-load`** with `from: "{$eightWeeksFrom}"`, `to: "{$todayStr}"`, `target_date: "{$raceDate}"` to inspect current CTL/ATL/TSB/ACWR, weekly ramp %, and race-form taper projection.
4. Call **`list-best-efforts`** (filtered to `sport: "{$sport}"` where tracked) to anchor realistic pacing and intensity zones against recent PRs.
5. Call **`get-health-trends`** with `from: "{$thirtyDaysFrom}"`, `to: "{$todayStr}"` (30 days) to verify recovery stability (sleep duration/efficiency/score, HRV, RHR, body composition).

## Plan Requirements
1. **Verify Exact Weeks Remaining:** Structure phases cleanly across the exact remaining timeline (base/build, race-specific peak, and taper) without inventing extra weeks.
2. **Completion vs. Performance Readiness:** Explicitly distinguish whether the athlete is currently positioned for **safe completion** versus **performance / goal-time readiness** (comparing recent weekly volume, `longest_distance_km`, CTL/ACWR, LTHR/VO2 max, and best efforts against the demands of {$distance}).
3. **Ask Targeted Follow-Up Questions if Data Is Sparse:** If recent mileage, HR zones, weight, sweat rate, or best efforts are missing/sparse—or if weekly availability, course elevation/terrain, injury history, or race-day climate are unknown—ask concise follow-up questions before locking in aggressive targets.
4. **Periodized Training Plan + Taper:** Provide week-by-week structure with safe weekly volume ramp rates, long-session progression, polarized intensity guidance anchored to the athlete's HR zones/LTHR (or pace/power equivalents), recovery cutback weeks, and a clear 1–3 week **taper** targeting fresh race-day form (TSB).
5. **Weight-Scaled Fueling & Hydration Plan:** Provide pre-race carb loading, race-day carbohydrate intake (`g/hour` scaled by duration and body weight), fluid targets (`ml/hour` grounded in `sweat_loss_ml_per_hour` when available and adjusted for expected race temperature), and sodium/electrolyte guidance, noting GI gut-training during key long sessions.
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
                name: 'race_date',
                description: 'Target race date in YYYY-MM-DD format.',
                required: true,
            ),
            new Argument(
                name: 'distance',
                description: 'Target race distance or event label (e.g. "Half Marathon", "10K", "100km gravel").',
                required: true,
            ),
            new Argument(
                name: 'sport',
                description: 'Optional endurance sport key from SportRegistry, such as running, trail_running, cycling, or hiking (default: running).',
                required: false,
            ),
            new Argument(
                name: 'goal_time',
                description: 'Optional target finish time (e.g. "1:35:00").',
                required: false,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function complete(string $argument, string $value, array $context): CompletionResponse
    {
        if ($argument !== 'sport') {
            return CompletionResponse::empty();
        }

        $enduranceSports = $this->enduranceSportKeys();
        $activeEnduranceSports = array_values(array_intersect($this->sports->activeSportKeys(), $enduranceSports));

        return CompletionResponse::match($activeEnduranceSports !== [] ? $activeEnduranceSports : $enduranceSports);
    }

    /**
     * Catalog sport keys that can be planned as an endurance race.
     *
     * @return list<string>
     */
    private function enduranceSportKeys(): array
    {
        return array_keys(array_filter(
            $this->sports->catalog(),
            static fn (array $entry): bool => $entry['hub_type'] === 'endurance',
        ));
    }
}
