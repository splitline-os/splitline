<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\RouteCluster;
use App\Services\Mcp\McpTelemetryHelper;
use App\Services\Routes\MatchedRouteService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('get-route-history')]
#[Description('Inspect full progression and weather/wind impact across all attempts on a matched route cluster (by route_id from list-matched-routes). Omits map polylines to stay compact.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetRouteHistoryTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly MatchedRouteService $routes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'route_id' => $schema->integer()->min(1)->description('Matched route cluster ID from list-matched-routes.')->required(),
            'sport' => $schema->string()->description('Optional sport filter when a route has multiple sport disciplines.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum attempts to return (1–100, default 50).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'route_id' => ['required', 'integer', 'min:1'],
            'sport' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $cluster = RouteCluster::query()->find((int) $validated['route_id']);

        if (! $cluster instanceof RouteCluster) {
            return Response::error("Matched route {$validated['route_id']} was not found.");
        }

        $sport = is_string($validated['sport'] ?? null) && trim($validated['sport']) !== '' ? trim($validated['sport']) : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;
        $detail = $this->routes->show($cluster, $sport);

        $route = is_array($detail['route'] ?? null) ? $detail['route'] : [];
        $distM = is_numeric($route['distance_meters'] ?? null) ? (float) $route['distance_meters'] : 0.0;
        $rawAttempts = is_array($detail['progression'] ?? null) ? $detail['progression'] : [];
        $attempts = [];

        foreach (array_slice(array_reverse($rawAttempts), 0, $limit) as $attempt) {
            if (! is_array($attempt)) {
                continue;
            }

            $avgSpeed = is_numeric($attempt['avg_speed'] ?? null) ? (float) $attempt['avg_speed'] : null;
            $attemptDistM = is_numeric($attempt['distance_meters'] ?? null) ? (float) $attempt['distance_meters'] : 0.0;

            $attempts[] = [
                'activity_id' => $attempt['activity_id'] ?? null,
                'name' => $attempt['name'] ?? null,
                'date' => $attempt['date'] ?? null,
                'started_at_local' => $attempt['started_at_local'] ?? null,
                'sport_key' => $attempt['sport_key'] ?? null,
                'distance_km' => round($attemptDistM / 1000.0, 2),
                'duration_seconds' => $attempt['duration_seconds'] ?? null,
                'normalized_duration_seconds' => $attempt['normalized_duration_seconds'] ?? null,
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($avgSpeed),
                'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($avgSpeed),
                'avg_hr' => $attempt['avg_hr'] ?? null,
                'max_hr' => $attempt['max_hr'] ?? null,
                'avg_power_w' => $attempt['avg_power'] ?? null,
                'rank' => $attempt['rank'] ?? null,
                'is_pr' => (bool) ($attempt['is_pr'] ?? false),
                'delta_pr_seconds' => $attempt['delta_seconds'] ?? null,
                'delta_median_seconds' => $attempt['delta_median_seconds'] ?? null,
                'weather' => $attempt['weather'] ?? null,
            ];
        }

        return Response::structured([
            'units' => 'metric',
            'route' => [
                'route_id' => $route['id'] ?? $cluster->id,
                'name' => $route['name'] ?? $cluster->displayName(),
                'place_label' => $route['place_label'] ?? null,
                'sport_key' => $route['sport_key'] ?? null,
                'sport_category' => $route['sport_category'] ?? null,
                'is_loop' => (bool) ($route['is_loop'] ?? false),
                'distance_km' => round($distM / 1000.0, 2),
                'elevation_gain_m' => $route['elevation_gain'] ?? null,
                'activity_count' => $route['activity_count'] ?? count($rawAttempts),
                'last_activity_at' => $route['last_activity_at'] ?? null,
            ],
            'summary' => $detail['summary'] ?? null,
            'weather_impact' => $detail['weather_impact'] ?? null,
            'total_attempts' => count($rawAttempts),
            'returned_attempts' => count($attempts),
            'attempts_recent_first' => $attempts,
        ]);
    }
}
