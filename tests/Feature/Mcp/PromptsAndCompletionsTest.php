<?php

use App\Mcp\Prompts\AnalyzeLifestyleExperimentPrompt;
use App\Mcp\Prompts\BuildRacePlanPrompt;
use App\Mcp\Prompts\CorrelateLabResultsPrompt;
use App\Mcp\Prompts\DailyTrainingGuidancePrompt;
use App\Mcp\Prompts\ReviewActivityPrompt;
use App\Mcp\Prompts\WeeklyTrainingBriefPrompt;
use App\Mcp\Servers\SplitlineServer;
use App\Models\Activity;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.display_timezone' => 'UTC',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('registers all 6 prompts when MCP_ENABLED=true and hides all of them when MCP_ENABLED=false', function () {
    $allPrompts = [
        CorrelateLabResultsPrompt::class,
        AnalyzeLifestyleExperimentPrompt::class,
        BuildRacePlanPrompt::class,
        ReviewActivityPrompt::class,
        DailyTrainingGuidancePrompt::class,
        WeeklyTrainingBriefPrompt::class,
    ];

    config(['splitline_mcp.enabled' => true]);

    SplitlineServer::prompts()->assertRegistered($allPrompts);

    config(['splitline_mcp.enabled' => false]);

    SplitlineServer::prompts()->assertNotRegistered($allPrompts);

    foreach ($allPrompts as $promptClass) {
        SplitlineServer::prompt($promptClass)->assertNotRegistered();
    }
});

it('renders correlate-lab-results with defaults, explicit dates, clinical guardrails, and rejects invalid inputs', function () {
    SplitlineServer::prompt(CorrelateLabResultsPrompt::class)
        ->assertOk()
        ->assertName('correlate-lab-results')
        ->assertSee([
            '`period_b`, 60 days ending on the draw date)',
            'compare-periods',
            'get-training-load',
            'get-health-trends',
            'clinical diagnosis',
            'doctor discussion questions',
        ]);

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '2026-06-15',
        'lookback_days' => '30',
    ])->assertOk()
        ->assertSee([
            '2026-06-15',
            '`period_b`, 30 days ending the day before the draw date):** `2026-05-16` to `2026-06-14`',
            '`2026-04-16` to `2026-05-15`',
            'Draw-date separation:',
            '`draw_date - 1 day`',
            'compare-periods',
            'get-training-load',
            'get-health-trends',
        ]);

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '',
        'lookback_days' => '',
    ])->assertOk()
        ->assertSee('`period_b`, 60 days ending on the draw date):** `2026-04-17` to `2026-06-15`');

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '06/15/2026',
    ])->assertHasErrors(['draw_date must be a valid YYYY-MM-DD date.']);

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'lookback_days' => '3',
    ])->assertHasErrors(['lookback_days must be at least 7 days.']);

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '2026-06-16',
    ])->assertHasErrors(['draw_date cannot be in the future (today is 2026-06-15).']);
});

it('defaults correlate-lab-results windows to end today when draw_date is omitted', function () {
    SplitlineServer::prompt(CorrelateLabResultsPrompt::class)
        ->assertOk()
        ->assertSee([
            'Not provided',
            '`period_b`, 60 days ending on the draw date):** `2026-04-17` to `2026-06-15`',
            '`period_a`, preceding 60 days):** `2026-02-16` to `2026-04-16`',
        ]);
});

it('resolves today in the display timezone when validating correlate-lab-results draw_date', function () {
    config(['app.display_timezone' => 'Pacific/Auckland']);

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '2026-06-16',
        'lookback_days' => '7',
    ])->assertOk()
        ->assertSee([
            '`period_b`, 7 days ending the day before the draw date):** `2026-06-09` to `2026-06-15`',
            'Draw-date separation:',
        ]);
});

it('renders analyze-lifestyle-experiment with matched baseline dates, confounders, and rejects invalid inputs', function () {
    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => '16:8 Intermittent Fasting',
        'start_date' => '2026-05-17',
    ])->assertOk()
        ->assertName('analyze-lifestyle-experiment')
        ->assertSee([
            '16:8 Intermittent Fasting',
            '`2026-05-17` to `2026-06-15`',
            '`2026-04-17` to `2026-05-16`',
            'compare-periods',
            'split_by_time_of_day: true',
            'RHR',
            'HRV',
            'sleep efficiency',
            'sleep score',
            'Body Composition',
            'Morning vs. Later Workout Output',
            'travel days',
            'ambient temperature',
            'life stress',
            'Positive Trends',
            'Negative Trade-Offs',
            'Practical Adjustments',
        ]);

    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => 'No Caffeine After 2pm',
        'start_date' => '2026-05-01',
        'end_date' => '2026-05-14',
    ])->assertOk()
        ->assertSee([
            'No Caffeine After 2pm',
            '`2026-05-01` to `2026-05-14`',
            '`2026-04-17` to `2026-04-30`',
        ]);

    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'start_date' => '2026-05-01',
    ])->assertHasErrors(['experiment_name is required']);

    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => 'Test',
        'start_date' => '2026-05-15',
        'end_date' => '2026-05-01',
    ])->assertHasErrors(['end_date must be on or after start_date.']);
});

it('limits an ongoing analyze-lifestyle-experiment window to data recorded through today', function () {
    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => 'Creatine',
        'start_date' => '2026-06-01',
        'end_date' => '2026-07-31',
    ])->assertOk()
        ->assertSee([
            '`period_b`, 15 days):** `2026-06-01` to `2026-06-15`',
            '`period_a`, 15 days):** `2026-05-17` to `2026-05-31`',
            '`2026-07-31` is in the future',
        ])
        ->assertDontSee('2026-07-31` to');
});

it('treats an analyze-lifestyle-experiment starting after today as not started even with an end_date', function () {
    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => 'Cold Plunge',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
    ])->assertOk()
        ->assertSee('the experiment has not started yet')
        ->assertDontSee('Active window');
});

it('caps analyze-lifestyle-experiment windows longer than 365 days to the most recent 365 days and notes non-adjacent windows', function () {
    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => 'Plant-Based Diet',
        'start_date' => '2025-01-01',
    ])->assertOk()
        ->assertSee([
            '`period_b`, 365 days (capped to the most recent 365 days',
            '`2025-06-16` to `2026-06-15`',
            '`period_a`, 365 days):** `2024-01-02` to `2024-12-31`',
            'Non-adjacent windows:',
            '`period_a` and `period_b` are non-adjacent',
            '`2025-01-01` to `2025-06-15`',
        ]);
});

it('renders build-race-plan with exact weeks remaining, defaults, goal time, and rejects invalid inputs', function () {
    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-08-27',
        'distance' => 'Half Marathon',
        'goal_time' => '1:32:00',
    ])->assertOk()
        ->assertName('build-race-plan')
        ->assertSee([
            '`running`',
            'Half Marathon',
            '`2026-08-27`',
            '`10 weeks, 3 days` (73 days',
            '`1:32:00`',
            'splitline://athlete/profile',
            'aggregate-activities',
            'longest_distance_km',
            'polarized_hr_split',
            'get-training-load',
            'target_date: "2026-08-27"',
            'list-best-efforts',
            'get-health-trends',
            'Completion vs. Performance Readiness',
            'taper',
            'Fueling & Hydration Plan',
        ]);

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-09-01',
        'distance' => '100km Gran Fondo',
        'sport' => 'biking',
    ])->assertOk()
        ->assertSee('`cycling`');

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => 'not-a-date',
        'distance' => '10K',
    ])->assertHasErrors(['race_date must be a valid YYYY-MM-DD date.']);

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-08-27',
        'distance' => '10K',
        'sport' => 'quidditch',
    ])->assertHasErrors(["Unknown endurance sport 'quidditch'"]);

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-08-27',
        'distance' => '10K',
        'sport' => 'cardio',
    ])->assertHasErrors(["Unknown endurance sport 'cardio'"]);
});

it('flags build-race-plan race dates that are today or in the past', function () {
    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-06-15',
        'distance' => '10K',
    ])->assertOk()
        ->assertSee('Race day is today (`2026-06-15`)');

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-06-01',
        'distance' => '10K',
    ])->assertOk()
        ->assertSee('`2026-06-01` is in the past relative to `2026-06-15`');
});

it('renders review-activity for both omitted and explicit activity_id and rejects invalid IDs', function () {
    SplitlineServer::prompt(ReviewActivityPrompt::class)
        ->assertOk()
        ->assertName('review-activity')
        ->assertSee([
            'list-activities',
            'get-activity-analysis',
            'get-activity-window',
            'Aerobic Decoupling',
            'Weather',
            'Pre-Activity Recovery Context',
        ]);

    SplitlineServer::prompt(ReviewActivityPrompt::class, [
        'activity_id' => '42',
    ])->assertOk()
        ->assertSee([
            'get-activity-analysis',
            'activity_id: 42',
            'get-activity-window',
        ]);

    SplitlineServer::prompt(ReviewActivityPrompt::class, [
        'activity_id' => '',
    ])->assertOk()
        ->assertSee('list-activities');

    SplitlineServer::prompt(ReviewActivityPrompt::class, [
        'activity_id' => '0',
    ])->assertHasErrors(['activity_id must be a positive integer Splitline activity ID.']);

    SplitlineServer::prompt(ReviewActivityPrompt::class, [
        'activity_id' => 'abc',
    ])->assertHasErrors(['activity_id must be a positive integer Splitline activity ID.']);
});

it('renders daily-training-guidance with default, sport, and recovery focus and rejects unknown focus', function () {
    SplitlineServer::prompt(DailyTrainingGuidancePrompt::class)
        ->assertOk()
        ->assertName('daily-training-guidance')
        ->assertSee([
            'get-athlete-state',
            'session type, target intensity',
            'Requested focus:** Open',
        ]);

    SplitlineServer::prompt(DailyTrainingGuidancePrompt::class, [
        'focus' => 'recovery',
    ])->assertOk()
        ->assertSee([
            '`recovery`',
            'active recovery',
            'get-athlete-state',
        ]);

    SplitlineServer::prompt(DailyTrainingGuidancePrompt::class, [
        'focus' => 'biking',
    ])->assertOk()
        ->assertSee('`cycling`');

    SplitlineServer::prompt(DailyTrainingGuidancePrompt::class, [
        'focus' => 'unknown_sport',
    ])->assertHasErrors(["Unknown focus 'unknown_sport'"]);
});

it('renders weekly-training-brief with Monday-aligned weeks, a comparison week, and rejects out-of-range weeks', function () {
    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class)
        ->assertOk()
        ->assertName('weekly-training-brief')
        ->assertSee([
            'Last `1 complete Monday–Sunday week` (`2026-06-08` to `2026-06-14`)',
            'Comparison week (baseline for the first week-over-week ramp %):** `2026-06-01` to `2026-06-07`',
            'Current week-to-date (partial, context only):** `2026-06-15` to `2026-06-15`',
            '`group_by: "week"`, `from: "2026-06-01"`, `to: "2026-06-15"`',
            '**`get-training-load`** with `from: "2026-06-01"`, `to: "2026-06-15"`',
            '**`get-health-trends`** with `from: "2026-06-08"`, `to: "2026-06-15"`',
            'get-athlete-state',
            'get-goals-and-gear',
        ]);

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class, [
        'weeks' => '4',
    ])->assertOk()
        ->assertSee([
            'Last `4 complete Monday–Sunday weeks` (`2026-05-18` to `2026-06-14`)',
            '`2026-05-11` to `2026-05-17`',
        ]);

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class, [
        'weeks' => '',
    ])->assertOk()
        ->assertSee('Last `1 complete Monday–Sunday week` (`2026-06-08` to `2026-06-14`)');

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class, [
        'weeks' => '0',
    ])->assertHasErrors(['weeks must be at least 1.']);

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class, [
        'weeks' => '13',
    ])->assertHasErrors(['weeks cannot exceed 12.']);
});

it('includes the current week in weekly-training-brief when today is Sunday', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-14 12:00:00', 'UTC'));

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class)
        ->assertOk()
        ->assertSee('Last `1 complete Monday–Sunday week` (`2026-06-08` to `2026-06-14`)')
        ->assertDontSee('Current week-to-date');
});

it('provides prefix-filtered endurance sport completions for build-race-plan', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'families' => [
            'running' => ['mode' => 'split', 'disciplines' => ['road_running', 'trail_running']],
            'cycling' => ['mode' => 'unified', 'disciplines' => ['road_cycling']],
        ],
        'secondary' => ['hiking', 'cardio'],
    ]);

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'sport', '')
        ->assertOk()
        ->assertHasCompletions(['road_running', 'trail_running', 'cycling', 'hiking'])
        ->assertCompletionValues(['road_running', 'trail_running', 'cycling', 'hiking']);

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'sport', 'tr')
        ->assertOk()
        ->assertCompletionValues(['trail_running']);

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'sport', 'cy')
        ->assertOk()
        ->assertCompletionValues(['cycling']);

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'distance', 'half')
        ->assertOk()
        ->assertCompletionValues([]);
});

it('falls back to every endurance sport for build-race-plan completions when none are active', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'families' => [
            'running' => ['mode' => 'off'],
            'cycling' => ['mode' => 'off'],
        ],
        'secondary' => ['swimming'],
    ]);

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'sport', 'tr')
        ->assertOk()
        ->assertCompletionValues(['trail_running', 'track_running', 'treadmill_running']);
});

it('provides recent non-excluded prefix-filtered activity_id completions for review-activity', function () {
    $older = Activity::factory()->create([
        'id' => 101,
        'started_at_local' => '2026-06-10 08:00:00',
    ]);
    $recent = Activity::factory()->create([
        'id' => 105,
        'started_at_local' => '2026-06-14 08:00:00',
    ]);
    $otherPrefix = Activity::factory()->create([
        'id' => 205,
        'started_at_local' => '2026-06-13 08:00:00',
    ]);
    $excluded = Activity::factory()->create([
        'id' => 109,
        'started_at_local' => '2026-06-15 08:00:00',
        'excluded_at' => now(),
    ]);

    SplitlineServer::completion(ReviewActivityPrompt::class, 'activity_id', '')
        ->assertOk()
        ->assertHasCompletions([(string) $recent->id, (string) $otherPrefix->id, (string) $older->id])
        ->assertCompletionValues([(string) $recent->id, (string) $otherPrefix->id, (string) $older->id]);

    SplitlineServer::completion(ReviewActivityPrompt::class, 'activity_id', '10')
        ->assertOk()
        ->assertCompletionValues([(string) $recent->id, (string) $older->id])
        ->assertDontSee((string) $excluded->id);

    SplitlineServer::completion(ReviewActivityPrompt::class, 'activity_id', 'abc')
        ->assertOk()
        ->assertCompletionValues([]);

    SplitlineServer::completion(ReviewActivityPrompt::class, 'unknown_arg', '10')
        ->assertOk()
        ->assertCompletionValues([]);
});

it('provides prefix-filtered active sport and recovery completions for daily-training-guidance', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'families' => [
            'running' => ['mode' => 'unified', 'disciplines' => ['road_running']],
            'cycling' => ['mode' => 'split', 'disciplines' => ['road_cycling', 'gravel_cycling']],
        ],
        'secondary' => ['cardio'],
    ]);

    SplitlineServer::completion(DailyTrainingGuidancePrompt::class, 'focus', '')
        ->assertOk()
        ->assertHasCompletions(['running', 'road_cycling', 'gravel_cycling', 'cardio', 'recovery'])
        ->assertCompletionValues(['running', 'road_cycling', 'gravel_cycling', 'cardio', 'recovery']);

    SplitlineServer::completion(DailyTrainingGuidancePrompt::class, 'focus', 'rec')
        ->assertOk()
        ->assertCompletionValues(['recovery']);

    SplitlineServer::completion(DailyTrainingGuidancePrompt::class, 'focus', 'r')
        ->assertOk()
        ->assertCompletionValues(['running', 'road_cycling', 'recovery']);

    SplitlineServer::completion(DailyTrainingGuidancePrompt::class, 'other', 'r')
        ->assertOk()
        ->assertCompletionValues([]);
});

it('executes zero SQL writes across all 6 prompts and all prompt completions', function () {
    $activity = Activity::factory()->create([
        'started_at_local' => '2026-06-14 08:00:00',
    ]);

    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    SplitlineServer::prompt(CorrelateLabResultsPrompt::class, [
        'draw_date' => '2026-06-15',
        'lookback_days' => '60',
    ])->assertOk();

    SplitlineServer::prompt(AnalyzeLifestyleExperimentPrompt::class, [
        'experiment_name' => '16:8 Intermittent Fasting',
        'start_date' => '2026-05-17',
    ])->assertOk();

    SplitlineServer::prompt(BuildRacePlanPrompt::class, [
        'race_date' => '2026-08-27',
        'distance' => 'Half Marathon',
        'sport' => 'running',
    ])->assertOk();

    SplitlineServer::prompt(ReviewActivityPrompt::class, [
        'activity_id' => (string) $activity->id,
    ])->assertOk();

    SplitlineServer::prompt(DailyTrainingGuidancePrompt::class, [
        'focus' => 'running',
    ])->assertOk();

    SplitlineServer::prompt(WeeklyTrainingBriefPrompt::class, [
        'weeks' => '2',
    ])->assertOk();

    SplitlineServer::completion(BuildRacePlanPrompt::class, 'sport', 'r')->assertOk();
    SplitlineServer::completion(ReviewActivityPrompt::class, 'activity_id', (string) $activity->id)->assertOk();
    SplitlineServer::completion(DailyTrainingGuidancePrompt::class, 'focus', 'rec')->assertOk();

    expect($writes)->toBe([]);
});
