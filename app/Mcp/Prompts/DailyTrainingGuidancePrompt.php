<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Support\SportRegistry;
use Closure;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Completions\CompletionResponse;
use Laravel\Mcp\Server\Contracts\Completable;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('daily-training-guidance')]
#[Description('Recommend today\'s training session intensity, duration, and focus based on current Splitline readiness, PMC training load, health baselines, and recent activities.')]
class DailyTrainingGuidancePrompt extends Prompt implements Completable
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly SportRegistry $sports,
    ) {}

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'focus' => [
                'nullable',
                'string',
                'max:64',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $normalized = $this->sports->normalizeKey($value);

                    if ($normalized !== 'recovery' && $this->sports->get($normalized) === null) {
                        $valid = implode(', ', [...array_keys($this->sports->catalog()), 'recovery']);
                        $fail("Unknown focus '{$value}'. Valid values: {$valid}.");
                    }
                },
            ],
        ]);

        $rawFocus = is_string($validated['focus'] ?? null) && trim($validated['focus']) !== ''
            ? $validated['focus']
            : null;
        $focus = $rawFocus !== null ? $this->sports->normalizeKey($rawFocus) : null;

        $focusLine = match (true) {
            $focus === 'recovery' => '- **Requested focus:** `recovery` — prioritize active recovery, mobility, sleep/fueling, or full rest rather than high-strain work.',
            $focus !== null => "- **Requested focus:** `{$focus}` — tailor today's recommended session to `{$focus}` (or recommend scaling back / active recovery if readiness and fatigue signals warrant it).",
            default => '- **Requested focus:** Open — choose the most appropriate sport/modality and intensity based on recent training mix and recovery signals.',
        };

        $instructions = <<<MARKDOWN
You are providing actionable daily training guidance grounded in the athlete's current Splitline state.

## Session Parameters
{$focusLine}

## Required Telemetry Workflow
1. Call **`get-athlete-state`** to retrieve today's training readiness, PMC snapshot (CTL, ATL, TSB, ACWR), 7-day and 28-day rolling load + polarized HR zone split, recent health baselines (sleep, HRV, RHR, stress, Body Battery), active goals/streaks, gear alerts, and the last 7 activities.
2. If you need HR/power zone thresholds to prescribe exact intensity targets, also read **`splitline://athlete/profile`**.

## Guidance Requirements
- **Today's Recommended Session:** Specify the recommended **session type, target intensity** (HR zone / RPE / effort cue), and **duration** (converting canonical metric outputs to the athlete's preferred `unit_system`).
- **Evidence-Based Rationale:** Ground the call in today's readiness score, TSB/ACWR fatigue balance, recent hard-session spacing, polarized HR distribution, and sleep/HRV/RHR trends.
- **Warm-Up Check & Conservative Fallback:** Provide a clear rule of thumb for adjusting mid-warm-up (e.g., dropping to easy Zone 1–2 or a shorter recovery session if legs feel heavy or HR drifts unusually high).
- **Goals & Gear Notes:** Mention any active streak/goal milestones or gear alerts surfaced by `get-athlete-state` if relevant to today's choice.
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
                name: 'focus',
                description: 'Optional sport key from SportRegistry or "recovery" to guide today\'s session.',
                required: false,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function complete(string $argument, string $value, array $context): CompletionResponse
    {
        if ($argument !== 'focus') {
            return CompletionResponse::empty();
        }

        $candidates = array_values(array_unique([
            ...$this->sports->activeSportKeys(),
            'recovery',
        ]));

        return CompletionResponse::match($candidates);
    }
}
