<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\AthleteStateService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get-athlete-state')]
#[Description('Get the athlete readiness snapshot, PMC training load (CTL/ATL/TSB/ACWR), 7d/28d rolling volume and polarized HR split, recent health baselines, active goals and streaks, gear alerts, and last 7 activities in canonical metric units.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetAthleteStateTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AthleteStateService $athleteState,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()
                ->description('Optional reference date in YYYY-MM-DD format (defaults to today in display timezone).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = is_string($validated['date'] ?? null) ? $validated['date'] : null;

        try {
            return Response::structured($this->athleteState->snapshot($date));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
