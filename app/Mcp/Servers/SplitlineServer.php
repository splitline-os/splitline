<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\AnalyzeLifestyleExperimentPrompt;
use App\Mcp\Prompts\BuildRacePlanPrompt;
use App\Mcp\Prompts\CorrelateLabResultsPrompt;
use App\Mcp\Prompts\DailyTrainingGuidancePrompt;
use App\Mcp\Prompts\ReviewActivityPrompt;
use App\Mcp\Prompts\WeeklyTrainingBriefPrompt;
use App\Mcp\Resources\ActivitySummaryResource;
use App\Mcp\Resources\AthleteProfileResource;
use App\Mcp\Resources\SplitlineGlossaryResource;
use App\Mcp\Resources\SplitlineOverviewResource;
use App\Mcp\Tools\AggregateActivitiesTool;
use App\Mcp\Tools\AnalyzeCorrelationsTool;
use App\Mcp\Tools\CompareActivitiesTool;
use App\Mcp\Tools\ComparePeriodsTool;
use App\Mcp\Tools\GetActivityAnalysisTool;
use App\Mcp\Tools\GetActivityWindowTool;
use App\Mcp\Tools\GetAthleteStateTool;
use App\Mcp\Tools\GetBestEffortHistoryTool;
use App\Mcp\Tools\GetHealthTrendsTool;
use App\Mcp\Tools\GetRouteHistoryTool;
use App\Mcp\Tools\GetSegmentHistoryTool;
use App\Mcp\Tools\GetTrainingLoadTool;
use App\Mcp\Tools\ListActivitiesTool;
use App\Mcp\Tools\ListBestEffortsTool;
use App\Mcp\Tools\ListMatchedRoutesTool;
use App\Mcp\Tools\ListSegmentsTool;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\ServerContext;

#[Name('Splitline')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
Splitline is a read-only personal endurance and health telemetry MCP server.

- All tools and resources are read-only and query local Splitline telemetry only (no mutations and no external network calls).
- Excluded activities are always omitted from metrics, baselines, and personal records. Separately, best-effort rows manually marked as excluded are omitted by default; `list-best-efforts` and `get-best-effort-history` accept an optional `include_excluded: true` flag to include those rows while keeping excluded activities hidden.
- Telemetry payloads use canonical metric/SI units (km, m, kg, °C, km/h, sec/km, ml); convert when presenting answers using the athlete's preferred unit system when needed.
- External context not stored in Splitline (such as blood test panels, fasting protocols/dates, target race dates, or injuries) should be taken from the user's conversation.
MARKDOWN)]
class SplitlineServer extends Server
{
    public int $defaultPaginationLength = 50;

    /**
     * @var array<int, class-string<Server\Tool>>
     */
    protected array $tools = [
        GetAthleteStateTool::class,
        ComparePeriodsTool::class,
        GetTrainingLoadTool::class,
        GetHealthTrendsTool::class,
        AggregateActivitiesTool::class,
        ListActivitiesTool::class,
        GetActivityAnalysisTool::class,
        GetActivityWindowTool::class,
        CompareActivitiesTool::class,
        AnalyzeCorrelationsTool::class,
        ListBestEffortsTool::class,
        GetBestEffortHistoryTool::class,
        ListMatchedRoutesTool::class,
        GetRouteHistoryTool::class,
        ListSegmentsTool::class,
        GetSegmentHistoryTool::class,
    ];

    /**
     * @var array<int, class-string<Server\Resource>>
     */
    protected array $resources = [
        SplitlineOverviewResource::class,
        AthleteProfileResource::class,
        SplitlineGlossaryResource::class,
        ActivitySummaryResource::class,
    ];

    /**
     * @var array<int, class-string<Server\Prompt>>
     */
    protected array $prompts = [
        CorrelateLabResultsPrompt::class,
        AnalyzeLifestyleExperimentPrompt::class,
        BuildRacePlanPrompt::class,
        ReviewActivityPrompt::class,
        DailyTrainingGuidancePrompt::class,
        WeeklyTrainingBriefPrompt::class,
    ];

    protected function boot(): void
    {
        $this->addCapability(self::CAPABILITY_COMPLETIONS);
    }

    public function createContext(): ServerContext
    {
        if (app()->runningInConsole()) {
            app(AppSettings::class)->flushMemo();
            app(SportRegistry::class)->flushMemo();
            app(HealthSourceRegistry::class)->flushMemo();
        }

        return parent::createContext();
    }
}
