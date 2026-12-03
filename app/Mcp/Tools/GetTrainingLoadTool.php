<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\TrainingLoadSummaryService;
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

#[Name('get-training-load')]
#[Description('Get cross-sport Performance Management Chart (CTL, ATL, TSB, ACWR, ramp rate) snapshot, weekly volume & load buckets with week-over-week % ramp rates, daily/weekly PMC series (auto-weekly > 90 days), and optional race/taper projection up to 120 days forward to target_date.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetTrainingLoadTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly TrainingLoadSummaryService $trainingLoadSummary,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('Window start date (YYYY-MM-DD).')
                ->required(),
            'to' => $schema->string()
                ->description('Window end date (YYYY-MM-DD).')
                ->required(),
            'sport' => $schema->string()
                ->description('Optional sport filter (defaults to all).'),
            'target_date' => $schema->string()
                ->description('Optional future target/race date (YYYY-MM-DD) for taper and race-form projection (up to 120 days forward).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sport' => ['nullable', 'string', 'max:64'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        /** @var string $from */
        $from = $validated['from'];
        /** @var string $to */
        $to = $validated['to'];
        $sport = is_string($validated['sport'] ?? null) ? $validated['sport'] : null;
        $targetDate = is_string($validated['target_date'] ?? null) ? $validated['target_date'] : null;

        try {
            return Response::structured($this->trainingLoadSummary->summary(
                from: $from,
                to: $to,
                sport: $sport,
                targetDate: $targetDate,
            ));
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }
    }
}
