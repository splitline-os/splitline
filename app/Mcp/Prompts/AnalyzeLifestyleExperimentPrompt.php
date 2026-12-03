<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('analyze-lifestyle-experiment')]
#[Description('Evaluate a lifestyle, nutrition, sleep, or fasting experiment by comparing a matched pre-experiment baseline against the active window across recovery, body composition, morning vs. later workout output, and confounders.')]
class AnalyzeLifestyleExperimentPrompt extends Prompt
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AppSettings $settings,
    ) {}

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'experiment_name' => ['required', 'string', 'max:120'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ], [
            'experiment_name.required' => 'experiment_name is required (for example, "16:8 intermittent fasting").',
            'start_date.required' => 'start_date is required in YYYY-MM-DD format.',
            'start_date.date_format' => 'start_date must be a valid YYYY-MM-DD date.',
            'end_date.date_format' => 'end_date must be a valid YYYY-MM-DD date.',
            'end_date.after_or_equal' => 'end_date must be on or after start_date.',
        ]);

        /** @var string $experimentName */
        $experimentName = trim($validated['experiment_name']);
        /** @var string $startDate */
        $startDate = $validated['start_date'];
        $endDate = is_string($validated['end_date'] ?? null) && trim($validated['end_date']) !== ''
            ? trim($validated['end_date'])
            : null;

        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $startDate, $timezone);
        $requestedEnd = $endDate !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $endDate, $timezone)
            : $today;
        $effectiveEnd = $requestedEnd->greaterThan($today) ? $today : $requestedEnd;

        if ($start->lessThanOrEqualTo($today)) {
            $rawWindowDays = (int) $start->diffInDays($effectiveEnd) + 1;
            $clampedDays = min(365, $rawWindowDays);
            $periodBStart = $rawWindowDays > 365
                ? $effectiveEnd->subDays(364)->format('Y-m-d')
                : $start->format('Y-m-d');
            $periodBEnd = $effectiveEnd->format('Y-m-d');
            $baselineEnd = $start->subDay();
            $baselineStart = $baselineEnd->subDays($clampedDays - 1);

            $windowNote = $rawWindowDays > 365
                ? ' (capped to the most recent 365 days per `compare-periods` window limits)'
                : '';
            $nonAdjacentNote = $rawWindowDays > 365
                ? "\n- **Non-adjacent windows:** Because the experiment spans {$rawWindowDays} days and `period_b` is capped to the most recent 365 days (`{$periodBStart}` to `{$periodBEnd}`) while `period_a` ends the day before `start_date` (`{$baselineEnd->format('Y-m-d')}`), `period_a` and `period_b` are non-adjacent — the earlier experiment dates (`{$startDate}` to `{$effectiveEnd->subDays(365)->format('Y-m-d')}`) fall in the gap between them."
                : '';
            $ongoingNote = $requestedEnd->greaterThan($today)
                ? "\n- **Planned end date:** `{$endDate}` is in the future, so the active window is limited to data recorded through today `{$today->format('Y-m-d')}`; treat conclusions as interim."
                : '';

            $windowBlock = <<<MARKDOWN
- **Experiment:** {$experimentName}
- **Active window (`period_b`, {$clampedDays} days{$windowNote}):** `{$periodBStart}` to `{$periodBEnd}`
- **Matched pre-experiment baseline (`period_a`, {$clampedDays} days):** `{$baselineStart->format('Y-m-d')}` to `{$baselineEnd->format('Y-m-d')}`{$nonAdjacentNote}{$ongoingNote}
MARKDOWN;
        } else {
            $windowBlock = <<<MARKDOWN
- **Experiment:** {$experimentName}
- **Start date:** `{$startDate}` (in the future relative to today `{$today->format('Y-m-d')}`)
- Note that the experiment has not started yet; confirm the intended dates with the user or capture a pre-experiment baseline first.
MARKDOWN;
        }

        $instructions = <<<MARKDOWN
You are evaluating the physiological and performance impact of a self-tracked lifestyle experiment using Splitline telemetry.

## Experiment Parameters
{$windowBlock}
- Splitline does not store fasting windows, meal timing, or protocol adherence logs; rely on the user's conversation for protocol details.

## Required Telemetry Workflow
1. Call **`compare-periods`** with **`split_by_time_of_day: true`**, passing the matched pre-experiment baseline as `period_a` and the active experiment window as `period_b`.
2. If inspecting adaptation over time (e.g. week-1 adjustment vs. later stabilization) or checking sparse metrics, supplement with **`get-health-trends`** across the combined date span.

## Evaluation Checklist
1. **Sample Size & Data Quality:** Report the `period_a` vs. `period_b` sample counts (`sleep_nights`, `hrv_nights`, `weight_measurements`, `activity_count`) and flag if the window is too short or sparse for confident conclusions.
2. **Recovery & Sleep:** Compare **RHR**, **HRV** (average plus % of nights in/above/below baseline), **sleep efficiency %**, **sleep score**, duration, deep/REM share, stress, and Body Battery.
3. **Body Composition:** Compare weight, body fat %, muscle mass, BMI, and body water % (noting start, end, average, and delta).
4. **Morning vs. Later Workout Output:** Use the `split_by_time_of_day` breakdown (`morning < 11:00` vs. `later >= 11:00`) to compare session count, Efficiency Factor (respecting the single combined dominant `ef_basis`), aerobic decoupling %, average speed/power, and average HR—explicitly checking for fasted or morning performance trade-offs.
5. **Confounders (Required):** Explicitly surface every confounder reported by `compare-periods`—**travel days**, **training volume/load % shifts**, **ambient temperature shifts**, and indoor/outdoor ratio changes—and **ask the user about life stress**, illness, adherence, hydration/electrolytes, or other concurrent habit changes.

## Output Structure
- **Positive Trends:** Improvements supported by adequate sample sizes and low confounder distortion.
- **Negative Trade-Offs:** Any dips in recovery, sleep efficiency, muscle mass, or morning vs. later workout output.
- **Confounders & Caveats:** What else changed between baseline and active periods, plus targeted clarifying questions (including life stress).
- **Practical Adjustments:** Concrete tweaks to test next (timing, fueling around key workouts, hydration, or extending the trial window).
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
                name: 'experiment_name',
                description: 'Name or description of the lifestyle experiment (e.g. "16:8 intermittent fasting").',
                required: true,
            ),
            new Argument(
                name: 'start_date',
                description: 'Experiment start date in YYYY-MM-DD format.',
                required: true,
            ),
            new Argument(
                name: 'end_date',
                description: 'Optional experiment end date in YYYY-MM-DD format (defaults to today).',
                required: false,
            ),
        ];
    }
}
