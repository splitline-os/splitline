<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use App\Services\Mcp\ActivityAnalyticsSummaryService;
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

#[Name('get-activity-analysis')]
#[Description('Get a compact single-activity analysis in canonical metric units: core metrics, extended FIT telemetry (feel, RPE, execution score, stamina, sweat loss, workout meta, biomechanics), derived aerobic decoupling/EF/pacing, HR/power zones, compact km splits and laps, weather, same-day health/readiness, peer comparison, matched route, segment highlights, PRs, and gear.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetActivityAnalysisTool extends Tool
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
            'activity_id' => $schema->integer()
                ->min(1)
                ->description('The non-excluded Splitline activity ID.')
                ->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'activity_id' => ['required', 'integer', 'min:1'],
        ]);

        // Query directly so NotExcludedScope hides excluded activities.
        $activity = Activity::query()->find((int) $validated['activity_id']);

        if ($activity === null) {
            return Response::error('Activity not found.');
        }

        return Response::structured($this->analytics->analyze($activity));
    }
}
