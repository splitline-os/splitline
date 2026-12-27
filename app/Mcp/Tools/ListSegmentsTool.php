<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Segments\SegmentQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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

#[Name('list-segments')]
#[Description('List personal segments and auto-detected climbs (Cat 4–HC) with distance, elevation gain, average/max grade, FIETS score, effort count, and PR elapsed time. Omits map polylines.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ListSegmentsTool extends Tool
{
    use ChecksMcpEnabled;

    /** @var list<string> */
    private const array VALID_KINDS = ['all', 'climb', 'custom', 'starred'];

    /** @var list<string> */
    private const array VALID_CATEGORIES = ['all', 'hc', 'cat1', 'cat2', 'cat3', 'cat4', 'uncategorized'];

    /** @var list<string> */
    private const array VALID_SORTS = ['efforts', 'recent', 'climb_score', 'elevation', 'distance'];

    public function __construct(
        private readonly SegmentQueryService $segments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(self::VALID_KINDS)->description('Filter by kind: all, climb, custom, or starred (default: all).'),
            'sport' => $schema->string()->description('Optional sport filter (e.g. running, road_running, cycling, all).'),
            'category' => $schema->string()->enum(self::VALID_CATEGORIES)->description('Optional climb category filter (hc, cat1, cat2, cat3, cat4, uncategorized).'),
            'search' => $schema->string()->description('Optional substring search across segment name and place label.'),
            'sort' => $schema->string()->enum(self::VALID_SORTS)->description('Sort order (default: efforts).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum segments to return (1–50, default 20).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'kind' => ['nullable', 'string', Rule::in(self::VALID_KINDS)],
            'sport' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', Rule::in(self::VALID_CATEGORIES)],
            'search' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', 'string', Rule::in(self::VALID_SORTS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;
        $payload = $this->segments->index([
            'kind' => $validated['kind'] ?? 'all',
            'sport' => $validated['sport'] ?? null,
            'category' => $validated['category'] ?? 'all',
            'search' => $validated['search'] ?? null,
            'sort' => $validated['sort'] ?? 'efforts',
        ]);

        $rawSegments = is_array($payload['segments'] ?? null) ? $payload['segments'] : [];
        $items = [];

        foreach (array_slice($rawSegments, 0, $limit) as $seg) {
            if (! is_array($seg)) {
                continue;
            }

            $distM = is_numeric($seg['distance_meters'] ?? null) ? (float) $seg['distance_meters'] : 0.0;

            $items[] = [
                'segment_id' => $seg['id'] ?? null,
                'name' => $seg['name'] ?? null,
                'place_label' => $seg['place_label'] ?? null,
                'kind' => $seg['kind'] ?? null,
                'sport_key' => $seg['sport_key'] ?? null,
                'sport_category' => $seg['sport_category'] ?? null,
                'climb_category' => $seg['climb_category'] ?? null,
                'distance_km' => round($distM / 1000.0, 2),
                'elevation_gain_m' => $seg['elevation_gain'] ?? null,
                'avg_grade_pct' => $seg['avg_grade_pct'] ?? null,
                'max_grade_pct' => $seg['max_grade_pct'] ?? null,
                'fiets_score' => $seg['fiets_score'] ?? null,
                'is_starred' => (bool) ($seg['is_starred'] ?? false),
                'effort_count' => $seg['effort_count'] ?? 0,
                'best_elapsed_seconds' => $seg['best_elapsed_seconds'] ?? null,
                'last_effort_at' => $seg['last_effort_at'] ?? null,
            ];
        }

        return Response::structured([
            'units' => 'metric',
            'filters' => $payload['filters'] ?? [],
            'total' => count($rawSegments),
            'count' => count($items),
            'segments' => $items,
        ]);
    }
}
