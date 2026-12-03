<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Completions\CompletionResponse;
use Laravel\Mcp\Server\Contracts\Completable;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('review-activity')]
#[Description('Perform a deep post-workout analysis of a Splitline activity covering execution, pacing, aerobic decoupling, weather/wind impact, and pre-activity recovery context.')]
class ReviewActivityPrompt extends Prompt implements Completable
{
    use ChecksMcpEnabled;

    private const int MAX_ACTIVITY_COMPLETIONS = 25;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'activity_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'activity_id.integer' => 'activity_id must be a positive integer Splitline activity ID.',
            'activity_id.min' => 'activity_id must be a positive integer Splitline activity ID.',
        ]);

        $activityId = is_numeric($validated['activity_id'] ?? null)
            ? (int) $validated['activity_id']
            : null;

        $targetInstruction = $activityId !== null
            ? "1. Call **`get-activity-analysis`** with `activity_id: {$activityId}`."
            : '1. Call **`list-activities`** with `limit: 1` (or `get-athlete-state`) to identify the most recent non-excluded activity ID, then call **`get-activity-analysis`** for that `activity_id`.';

        $instructions = <<<MARKDOWN
You are performing a thorough post-workout review of a Splitline activity.

## Required Telemetry Workflow
{$targetInstruction}
2. Inspect splits, laps, climbs, and cardiac drift. Whenever a pacing fade, lap anomaly, surge, or climb stands out, call **`get-activity-window`** (slicing by `lap_index`, `start_seconds`/`end_seconds`, or `start_distance_m`/`end_distance_m`) to inspect that segment directly rather than guessing.
3. Convert canonical metric/SI values to the athlete's preferred `unit_system` when presenting pace, speed, distance, and temperature.

## Analysis Dimensions
- **Execution & Pacing:** Evaluate pacing strategy, split ratio, HR/power zone distribution, polarized HR split, workout execution score/feel/RPE/stamina (when present), peer comparison against similar-distance efforts, matched route history, segment highlights, and PRs.
- **Aerobic Decoupling & Efficiency:** Interpret Efficiency Factor (explicitly noting its `power` or `speed` basis) and `decoupling_pct` (`< 5%` well coupled, `5–10%` moderate drift, `> 10%` high drift) alongside lap/split progression.
- **Weather & Environmental Context:** Factor in temperature, humidity, wind speed/direction (headwind/crosswind/tailwind breakdown), indoor vs. outdoor conditions, and sweat loss / hydration telemetry if recorded.
- **Pre-Activity Recovery Context:** Connect the performance to pre-activity readiness, same-day sleep, HRV, resting HR, and stress so fatigue or recovery status is not misattributed to fitness loss.

## Output Structure
- **Session Verdict:** 2–3 sentence summary of how the workout went relative to peers and conditions.
- **Execution, Pacing & Decoupling:** Specific numbers from splits/laps (and any `get-activity-window` slices inspected).
- **Weather & Pre-Activity Recovery Context:** External and physiological factors shaping the effort.
- **Takeaways & Next-Step Adjustments:** 2–3 concrete coaching takeaways (pacing, fueling/hydration, or recovery before the next key session).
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
                name: 'activity_id',
                description: 'Optional Splitline activity ID to review (defaults to the most recent non-excluded activity).',
                required: false,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function complete(string $argument, string $value, array $context): CompletionResponse
    {
        if ($argument !== 'activity_id') {
            return CompletionResponse::empty();
        }

        $prefix = trim($value);

        if ($prefix !== '' && ! ctype_digit($prefix)) {
            return CompletionResponse::empty();
        }

        /** @var list<string> $activityIds */
        $activityIds = Activity::query()
            ->select(['id'])
            ->when($prefix !== '', static function (Builder $query) use ($prefix): void {
                $query->whereRaw('CAST(id AS TEXT) LIKE ?', [$prefix.'%']);
            })
            ->orderByDesc('started_at_local')
            ->orderByDesc('id')
            ->limit(self::MAX_ACTIVITY_COMPLETIONS)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return CompletionResponse::result($activityIds);
    }
}
