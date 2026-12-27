<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\McpTelemetryHelper;
use App\Services\Routes\MatchedRouteService;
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

#[Name('list-matched-routes')]
#[Description('List automatically matched repeated outdoor routes ("same loop" clusters with >= 2 attempts) with distance, elevation gain, attempt counts, PR/median/latest times and paces, and trend delta. Omits map polylines to stay compact.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ListMatchedRoutesTool extends Tool
{
    use ChecksMcpEnabled;

    /** @var list<string> */
    private const array VALID_SORTS = ['count', 'recent', 'distance', 'elevation'];

    public function __construct(
        private readonly MatchedRouteService $routes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sport' => $schema->string()->description('Optional sport filter (e.g. running, road_running, cycling, all).'),
            'search' => $schema->string()->description('Optional case-insensitive substring search across route name and place label.'),
            'sort' => $schema->string()->enum(self::VALID_SORTS)->description('Sort order (default: count).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum routes to return (1–50, default 20).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sport' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', 'string', Rule::in(self::VALID_SORTS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;
        $payload = $this->routes->index([
            'sport' => $validated['sport'] ?? null,
            'search' => $validated['search'] ?? null,
            'sort' => $validated['sort'] ?? 'count',
        ]);

        $rawRoutes = is_array($payload['routes'] ?? null) ? $payload['routes'] : [];
        $items = [];

        foreach (array_slice($rawRoutes, 0, $limit) as $route) {
            if (! is_array($route)) {
                continue;
            }

            $distM = is_numeric($route['distance_meters'] ?? null) ? (float) $route['distance_meters'] : 0.0;
            $prSpeed = is_numeric($route['pr_speed_mps'] ?? null) ? (float) $route['pr_speed_mps'] : null;
            $medianSpeed = is_numeric($route['median_speed_mps'] ?? null) ? (float) $route['median_speed_mps'] : null;
            $latestSpeed = is_numeric($route['latest_speed_mps'] ?? null) ? (float) $route['latest_speed_mps'] : null;

            $items[] = [
                'route_id' => $route['id'] ?? null,
                'name' => $route['name'] ?? null,
                'place_label' => $route['place_label'] ?? null,
                'sport_key' => $route['sport_key'] ?? null,
                'sport_category' => $route['sport_category'] ?? null,
                'is_loop' => (bool) ($route['is_loop'] ?? false),
                'distance_km' => round($distM / 1000.0, 2),
                'elevation_gain_m' => is_numeric($route['elevation_gain'] ?? null) ? round((float) $route['elevation_gain'], 1) : null,
                'activity_count' => $route['activity_count'] ?? 0,
                'last_activity_at' => $route['last_activity_at'] ?? null,
                'pr_duration_seconds' => $route['pr_duration_seconds'] ?? null,
                'pr_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($prSpeed),
                'pr_date' => $route['pr_date'] ?? null,
                'pr_activity_id' => $route['pr_activity_id'] ?? null,
                'median_duration_seconds' => $route['median_duration_seconds'] ?? null,
                'median_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($medianSpeed),
                'latest_duration_seconds' => $route['latest_duration_seconds'] ?? null,
                'latest_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($latestSpeed),
                'latest_date' => $route['latest_date'] ?? null,
                'trend_delta_seconds' => $route['trend_delta_seconds'] ?? null,
            ];
        }

        return Response::structured([
            'units' => 'metric',
            'filters' => $payload['filters'] ?? [],
            'total' => count($rawRoutes),
            'count' => count($items),
            'routes' => $items,
        ]);
    }
}
