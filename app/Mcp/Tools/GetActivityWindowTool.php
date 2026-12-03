<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use App\Services\Mcp\ActivityAnalyticsSummaryService;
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

#[Name('get-activity-window')]
#[Description('Get a bounded, uniformly downsampled telemetry stream slice (<= 300 points, default 200) for a single non-excluded activity, optionally sliced by one mutually exclusive selector: lap_index, start_seconds/end_seconds, or start_distance_m/end_distance_m.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetActivityWindowTool extends Tool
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
            'lap_index' => $schema->integer()
                ->min(1)
                ->description('Optional 1-based lap index to slice (mutually exclusive with time and distance selectors).'),
            'start_seconds' => $schema->number()
                ->min(0)
                ->description('Optional elapsed start time in seconds (mutually exclusive with lap_index and distance selectors).'),
            'end_seconds' => $schema->number()
                ->min(0)
                ->description('Optional elapsed end time in seconds (must be >= start_seconds; mutually exclusive with lap_index and distance selectors).'),
            'start_distance_m' => $schema->number()
                ->min(0)
                ->description('Optional start distance in meters (mutually exclusive with lap_index and time selectors).'),
            'end_distance_m' => $schema->number()
                ->min(0)
                ->description('Optional end distance in meters (must be >= start_distance_m; mutually exclusive with lap_index and time selectors).'),
            'max_points' => $schema->integer()
                ->min(ActivityAnalyticsSummaryService::MIN_WINDOW_POINTS)
                ->max(ActivityAnalyticsSummaryService::MAX_WINDOW_POINTS)
                ->description('Maximum downsampled points to return (10–300, default 200).'),
            'fields' => $schema->array()
                ->items($schema->string()->enum(ActivityAnalyticsSummaryService::ALLOWED_WINDOW_FIELDS))
                ->description('Optional list of telemetry fields to include per point.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'activity_id' => ['required', 'integer', 'min:1'],
            'lap_index' => ['nullable', 'integer', 'min:1'],
            'start_seconds' => ['nullable', 'numeric', 'min:0'],
            'end_seconds' => ['nullable', 'numeric', 'min:0'],
            'start_distance_m' => ['nullable', 'numeric', 'min:0'],
            'end_distance_m' => ['nullable', 'numeric', 'min:0'],
            'max_points' => [
                'nullable',
                'integer',
                'min:'.ActivityAnalyticsSummaryService::MIN_WINDOW_POINTS,
                'max:'.ActivityAnalyticsSummaryService::MAX_WINDOW_POINTS,
            ],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['string', Rule::in(ActivityAnalyticsSummaryService::ALLOWED_WINDOW_FIELDS)],
        ]);

        try {
            $this->analytics->validateWindowParams($validated);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        $activity = Activity::query()->find((int) $validated['activity_id']);

        if ($activity === null) {
            return Response::error('Activity not found.');
        }

        try {
            return Response::structured($this->analytics->window($activity, $validated));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
