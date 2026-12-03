<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\HealthTrendsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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

#[Name('get-health-trends')]
#[Description('Get daily or weekly health telemetry trends (auto-weekly when range > 90 days) with summary statistics (n, min, max, avg, first, latest, delta) for sleep (including sleep efficiency %), HRV, daily metrics (RHR, stress, Body Battery, SpO2, calories, travel days), full body composition, VO2 max, and fitness age.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetHealthTrendsTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly HealthTrendsService $healthTrends,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('Window start date (YYYY-MM-DD).')
                ->required(),
            'to' => $schema->string()
                ->description('Window end date (YYYY-MM-DD).')
                ->required(),
            'metrics' => $schema->array()
                ->items($schema->string()->enum(HealthTrendsService::SUPPORTED_METRICS))
                ->description('Optional subset of health metric domains: sleep, hrv, daily, weight, vo2_max, fitness_age. Defaults to all.'),
            'granularity' => $schema->string()
                ->enum(['daily', 'weekly'])
                ->description('Optional granularity override (defaults to daily for <= 90 days, weekly for > 90 days).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'metrics' => ['nullable', 'array'],
            'metrics.*' => ['string', Rule::in(HealthTrendsService::SUPPORTED_METRICS)],
            'granularity' => ['nullable', 'string', Rule::in(['daily', 'weekly'])],
        ]);

        /** @var string $from */
        $from = $validated['from'];
        /** @var string $to */
        $to = $validated['to'];
        /** @var list<string>|null $metrics */
        $metrics = is_array($validated['metrics'] ?? null) ? array_values($validated['metrics']) : null;
        $granularity = is_string($validated['granularity'] ?? null) ? $validated['granularity'] : null;

        try {
            return Response::structured($this->healthTrends->trends(
                from: $from,
                to: $to,
                metrics: $metrics,
                granularity: $granularity,
            ));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
