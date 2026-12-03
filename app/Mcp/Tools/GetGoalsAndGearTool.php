<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Gear\GearService;
use App\Services\Goals\GoalProgressService;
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

#[Name('get-goals-and-gear')]
#[Description('Get evaluated training goals, daily/weekly consistency streaks, and active (plus optional retired) gear items with mileage in km and wear alerts.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetGoalsAndGearTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly GoalProgressService $goals,
        private readonly GearService $gear,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_archived_goals' => $schema->boolean()
                ->description('Include archived goals alongside active goals (default false).'),
            'include_retired_gear' => $schema->boolean()
                ->description('Include retired gear items alongside active gear (default false).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'include_archived_goals' => ['nullable', 'boolean'],
            'include_retired_gear' => ['nullable', 'boolean'],
        ]);

        $includeArchivedGoals = (bool) ($validated['include_archived_goals'] ?? false);
        $includeRetiredGear = (bool) ($validated['include_retired_gear'] ?? false);

        $goalsData = $this->goals->dashboardData();
        $gearData = $this->gear->list();

        $activeGear = array_map($this->formatGearItem(...), $gearData['active']);
        $retiredGear = $includeRetiredGear
            ? array_map($this->formatGearItem(...), $gearData['retired'])
            : [];

        $alerts = array_values(array_filter(
            $activeGear,
            static fn (array $item): bool => $item['alert_status'] !== 'ok',
        ));

        return Response::structured([
            'units' => 'metric',
            'goals' => [
                'active' => $goalsData['active'],
                'archived' => $includeArchivedGoals ? $goalsData['archived'] : [],
                'streaks' => $goalsData['streaks'],
            ],
            'gear' => [
                'summary' => [
                    'active_count' => $gearData['summary']['active_count'],
                    'retired_count' => $gearData['summary']['retired_count'],
                    'alerts_count' => $gearData['summary']['alerts_count'],
                    'total_distance_km' => round($gearData['summary']['total_distance_meters'] / 1000.0, 1),
                ],
                'alerts' => $alerts,
                'active' => $activeGear,
                'retired' => $retiredGear,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function formatGearItem(array $item): array
    {
        $initialM = (float) ($item['initial_distance_meters'] ?? 0.0);
        $loggedM = (float) ($item['logged_distance_meters'] ?? 0.0);
        $totalM = (float) ($item['total_distance_meters'] ?? 0.0);
        $maxM = isset($item['max_distance_meters']) && is_numeric($item['max_distance_meters'])
            ? (float) $item['max_distance_meters']
            : null;

        return [
            'id' => $item['id'],
            'name' => $item['name'],
            'brand' => $item['brand'],
            'model' => $item['model'],
            'type' => $item['type'],
            'default_sport' => $item['default_sport'],
            'initial_distance_km' => round($initialM / 1000.0, 1),
            'logged_distance_km' => round($loggedM / 1000.0, 1),
            'total_distance_km' => round($totalM / 1000.0, 1),
            'max_distance_km' => $maxM !== null ? round($maxM / 1000.0, 1) : null,
            'usage_pct' => $item['usage_pct'],
            'alert_status' => $item['alert_status'],
            'activity_count' => $item['activity_count'],
            'purchased_at' => $item['purchased_at'],
            'retired_at' => $item['retired_at'],
            'is_retired' => $item['is_retired'],
            'notes' => $item['notes'],
        ];
    }
}
