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

#[Name('correlate-lab-results')]
#[Description('Contextualize blood test or clinical lab results against historical Splitline training load, recovery, sleep efficiency, and health telemetry without making clinical diagnoses.')]
class CorrelateLabResultsPrompt extends Prompt
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AppSettings $settings,
    ) {}

    public function handle(Request $request): Response
    {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->format('Y-m-d');

        $validated = $request->validate([
            'draw_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:180'],
        ], [
            'draw_date.date_format' => 'draw_date must be a valid YYYY-MM-DD date.',
            'draw_date.before_or_equal' => "draw_date cannot be in the future (today is {$today}).",
            'lookback_days.integer' => 'lookback_days must be a whole number of days between 7 and 180.',
            'lookback_days.min' => 'lookback_days must be at least 7 days.',
            'lookback_days.max' => 'lookback_days cannot exceed 180 days.',
        ]);

        $drawDate = is_string($validated['draw_date'] ?? null) && trim($validated['draw_date']) !== ''
            ? trim($validated['draw_date'])
            : null;
        $lookbackDays = is_numeric($validated['lookback_days'] ?? null)
            ? (int) $validated['lookback_days']
            : 60;

        if ($drawDate !== null) {
            $drawCarbon = CarbonImmutable::createFromFormat('!Y-m-d', $drawDate, $timezone);
            $periodBEnd = $drawCarbon->subDay();
            $periodBTo = $periodBEnd->format('Y-m-d');
            $periodBFrom = $periodBEnd->subDays($lookbackDays - 1)->format('Y-m-d');
            $periodAFrom = $periodBEnd->subDays(($lookbackDays * 2) - 1)->format('Y-m-d');
            $periodATo = $periodBEnd->subDays($lookbackDays)->format('Y-m-d');

            $dateContext = <<<MARKDOWN
- **Lab draw date:** `{$drawDate}`
- **Pre-draw lookback window (`period_b`, {$lookbackDays} days ending the day before the draw date):** `{$periodBFrom}` to `{$periodBTo}`
- **Matched prior baseline (`period_a`, preceding {$lookbackDays} days):** `{$periodAFrom}` to `{$periodATo}`
- **Combined pre-draw trend window:** `{$periodAFrom}` to `{$periodBTo}`
- **Draw-date separation:** `period_b` ends on `{$periodBTo}` (`draw_date - 1 day`) so workouts recorded later on `{$drawDate}` do not contaminate pre-draw evidence. If morning-of-draw sleep, HRV, RHR, or pre-draw activity timing matters, inspect `{$drawDate}` separately (e.g. via `get-athlete-state` or `list-activities`) while keeping any post-draw workouts distinct from pre-draw telemetry.
MARKDOWN;
        } else {
            $anchor = CarbonImmutable::createFromFormat('!Y-m-d', $today, $timezone);
            $periodBFrom = $anchor->subDays($lookbackDays - 1)->format('Y-m-d');
            $periodAFrom = $anchor->subDays(($lookbackDays * 2) - 1)->format('Y-m-d');
            $periodATo = $anchor->subDays($lookbackDays)->format('Y-m-d');

            $dateContext = <<<MARKDOWN
- **Lab draw date:** Not provided — the windows below assume a recent draw ending today `{$today}`. Ask the user for the exact blood draw date and, if it differs, shift both windows so `period_b` ends the day before the draw date (and inspect the draw date itself separately so post-draw workouts remain distinct from pre-draw evidence).
- **Lookback window (`period_b`, {$lookbackDays} days ending on the draw date):** `{$periodBFrom}` to `{$today}`
- **Matched prior baseline (`period_a`, preceding {$lookbackDays} days):** `{$periodAFrom}` to `{$periodATo}`
- **Combined trend window:** `{$periodAFrom}` to `{$today}`
MARKDOWN;
        }

        $instructions = <<<MARKDOWN
You are helping an athlete contextualize their blood test or clinical lab results against their historical Splitline endurance and health telemetry.

## Parameters & Context
{$dateContext}
- Splitline does **not** store lab panels or clinical biomarkers; rely on the lab values and reference ranges the user provides in this conversation.
- Convert canonical metric/SI tool outputs to the athlete's preferred `unit_system` (from `splitline://overview` or `get-athlete-state`) when presenting numbers.

## Required Telemetry Workflow
1. Call **`compare-periods`** comparing the matched prior baseline (`period_a`) against the `{$lookbackDays}`-day pre-draw lookback window (`period_b`) to evaluate changes in resting HR, HRV, sleep duration/score/efficiency, stress, body composition, training load, and built-in confounders (travel days, volume shift, ambient temperature).
2. Call **`get-training-load`** across the combined baseline + lookback window to inspect weekly volume/load ramp rates (flagging spikes or sustained overload), CTL/ATL/TSB, and ACWR leading into the draw date.
3. Call **`get-health-trends`** across the same window for sleep (duration, efficiency %, score), HRV, daily metrics (RHR, stress, Body Battery, SpO2, respiration, calories, travel days), and weight/body composition.

## Analysis & Clinical Guardrails
- **Highlight plausible lifestyle & training correlations:** Connect shifts in training volume/intensity, sustained negative TSB or elevated ACWR, elevated resting HR, suppressed HRV, declining sleep efficiency, body-weight/energy-balance shifts, or travel/heat confounders to the lab markers the user shared (note also whether a hard workout in the 24–72 hours before the draw could transiently perturb markers like CK, AST/ALT, creatinine, ferritin, or inflammatory markers).
- **Clearly separate correlation from clinical diagnosis:** State explicitly that physiological telemetry correlations are **not** a clinical diagnosis, cannot rule out medical conditions, and must not replace evaluation by a qualified clinician. Do not prescribe medications, dosages, or clinical treatments.
- **Ask clarifying questions** where needed to tighten context (e.g. exact biomarker values/units and lab reference ranges if not yet provided, fasting status and time of draw, hard training within 48 hours of the draw, recent illness/infection, altitude/travel, dietary/supplement changes, or major life stress).
- **Propose concrete doctor discussion questions:** Close with 4–6 specific, prioritized questions the athlete can bring to their physician, tied directly to the observed biomarker results and Splitline training/recovery context.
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
                name: 'draw_date',
                description: 'Optional lab draw date in YYYY-MM-DD format.',
                required: false,
            ),
            new Argument(
                name: 'lookback_days',
                description: 'Number of days before draw_date to compare against a matched prior baseline (7-180, default: 60).',
                required: false,
            ),
        ];
    }
}
