<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\ActivityAnalyticsSummaryService;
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

#[Name('compare-activities')]
#[Description('Side-by-side normalized comparison of 2 to 5 unique non-excluded activities in canonical metric units (headline metrics, derived EF/decoupling/pacing, polarized HR split, per-zone HR and power breakdowns, weather/wind, pre-activity readiness, and deltas vs the first baseline activity) without loading raw 1Hz stream series.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class CompareActivitiesTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly ActivityAnalyticsSummaryService $analytics,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'activity_ids' => $schema->array()
                ->items($schema->integer()->min(1))
                ->min(2)
                ->max(5)
                ->description('Ordered list of 2 to 5 unique activity IDs to compare (first ID is the required non-excluded baseline).')
                ->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'activity_ids' => ['required', 'array', 'min:2', 'max:5'],
            'activity_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        /** @var list<int> $ids */
        $ids = array_values(array_map('intval', $validated['activity_ids']));

        try {
            return Response::structured($this->analytics->compare($ids));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
