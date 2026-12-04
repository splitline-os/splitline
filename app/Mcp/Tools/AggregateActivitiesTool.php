<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\ActivityAggregationService;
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

#[Name('aggregate-activities')]
#[Description('Aggregate non-excluded activities via SQL grouped by week, month, year, sport_category, discipline, weekday, or hour, returning volume totals, longest_distance_km, longest_duration_hours, avg HR/power, load, dominant-basis EF/decoupling, and polarized HR split.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class AggregateActivitiesTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly ActivityAggregationService $aggregation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_by' => $schema->string()
                ->enum(ActivityAggregationService::VALID_GROUP_BY)
                ->description('Grouping dimension: week, month, year, sport_category, discipline, weekday, or hour.')
                ->required(),
            'sport' => $schema->string()->description('Optional sport filter (e.g. running, road_running, cycling, all).'),
            'discipline' => $schema->string()->description('Optional effective discipline filter (e.g. road, trail, track, gravel, mtb).'),
            'from' => $schema->string()->description('Optional start date (YYYY-MM-DD).'),
            'to' => $schema->string()->description('Optional end date (YYYY-MM-DD).'),
            'is_indoor' => $schema->boolean()->description('Optional indoor/outdoor filter.'),
            'time_of_day' => $schema->string()
                ->enum(['morning', 'afternoon', 'evening'])
                ->description('Optional start time bucket: morning (<11:00), afternoon (11:00-16:59), evening (>=17:00).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($request->get('gear_item_id') !== null) {
            return Response::error('The gear_item_id filter has been removed because Gear tracking is no longer supported.');
        }

        $emptyToNull = [];

        foreach (['sport', 'discipline', 'from', 'to', 'time_of_day'] as $field) {
            $value = $request->get($field);

            if (is_string($value) && trim($value) === '') {
                $emptyToNull[$field] = null;
            }
        }

        if ($emptyToNull !== []) {
            $request->merge($emptyToNull);
        }

        $validated = $request->validate([
            'group_by' => ['required', 'string', Rule::in(ActivityAggregationService::VALID_GROUP_BY)],
            'sport' => ['nullable', 'string', 'max:64'],
            'discipline' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'is_indoor' => ['nullable', 'boolean'],
            'time_of_day' => ['nullable', 'string', Rule::in(['morning', 'afternoon', 'evening'])],
        ]);

        try {
            return Response::structured($this->aggregation->aggregate($validated));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
