<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\CorrelationAnalysisService;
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

#[Name('analyze-correlations')]
#[Description('Run cross-domain correlation analyses (sleep_vs_performance, hrv_vs_performance, weather_impact, workout_to_recovery, schedule_patterns, aerobic_efficiency_trend, or route_comparison) with compact bucket summaries, Pearson r/p-value statistics, and takeaways (omitting raw scatter arrays).')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class AnalyzeCorrelationsTool extends Tool
{
    use ChecksMcpEnabled;

    /** @var list<string> */
    private const array VALID_RANGES = ['90d', '180d', '1y', 'all'];

    public function __construct(
        private readonly CorrelationAnalysisService $correlations,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'analysis' => $schema->string()
                ->enum(CorrelationAnalysisService::ALL_ANALYSES)
                ->description('Correlation analysis to run.')
                ->required(),
            'sport' => $schema->string()
                ->description('Optional sport filter (e.g. running, cycling, road_running, all). The five standard analyses default to running; aerobic_efficiency_trend and route_comparison default to all sports.'),
            'range' => $schema->string()
                ->enum(self::VALID_RANGES)
                ->description('Optional date range: 90d, 180d, 1y, or all.'),
            'months' => $schema->integer()
                ->min(1)
                ->max(60)
                ->description('Optional month lookback for aerobic_efficiency_trend (default 12).'),
            'activity_id' => $schema->integer()
                ->min(1)
                ->description('Optional reference activity ID for route_comparison.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'analysis' => ['required', 'string', Rule::in(CorrelationAnalysisService::ALL_ANALYSES)],
            'sport' => ['nullable', 'string', 'max:64'],
            'range' => ['nullable', 'string', Rule::in(self::VALID_RANGES)],
            'months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'activity_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            return Response::structured($this->correlations->analyze($validated));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
