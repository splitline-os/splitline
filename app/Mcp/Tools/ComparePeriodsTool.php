<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\PeriodComparisonService;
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

#[Name('compare-periods')]
#[Description('Compare recovery, sleep efficiency, body composition, training load, and workout performance (EF on a single combined dominant output basis, decoupling, optional morning vs later split) between two date ranges, with built-in confounder checks (travel days, volume shift, ambient temperature, indoor ratio).')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ComparePeriodsTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly PeriodComparisonService $periodComparison,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'period_a' => $schema->object([
                'from' => $schema->string()->description('Baseline start date (YYYY-MM-DD).')->required(),
                'to' => $schema->string()->description('Baseline end date (YYYY-MM-DD).')->required(),
            ])->description('Baseline date window (max 365 days).')->required(),
            'period_b' => $schema->object([
                'from' => $schema->string()->description('Comparison start date (YYYY-MM-DD).')->required(),
                'to' => $schema->string()->description('Comparison end date (YYYY-MM-DD).')->required(),
            ])->description('Comparison date window (max 365 days).')->required(),
            'sport' => $schema->string()
                ->description('Optional sport filter (e.g. running, road_running, trail_running, cycling, road_cycling, mtb_cycling, all).'),
            'split_by_time_of_day' => $schema->boolean()
                ->description('When true, split workout performance into morning (< 11:00 local) vs later (>= 11:00 local) for each period.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'period_a' => ['required', 'array'],
            'period_a.from' => ['required', 'date_format:Y-m-d'],
            'period_a.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_a.from'],
            'period_b' => ['required', 'array'],
            'period_b.from' => ['required', 'date_format:Y-m-d'],
            'period_b.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_b.from'],
            'sport' => ['nullable', 'string', 'max:64'],
            'split_by_time_of_day' => ['nullable', 'boolean'],
        ]);

        /** @var array{from: string, to: string} $periodA */
        $periodA = $validated['period_a'];
        /** @var array{from: string, to: string} $periodB */
        $periodB = $validated['period_b'];
        $sport = is_string($validated['sport'] ?? null) ? $validated['sport'] : null;
        $splitByTimeOfDay = (bool) ($validated['split_by_time_of_day'] ?? false);

        try {
            return Response::structured($this->periodComparison->compare(
                periodA: $periodA,
                periodB: $periodB,
                sport: $sport,
                splitByTimeOfDay: $splitByTimeOfDay,
            ));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
