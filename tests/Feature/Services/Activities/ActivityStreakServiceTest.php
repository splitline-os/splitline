<?php

use App\Models\Activity;
use App\Services\Activities\ActivityStreakService;
use Carbon\CarbonImmutable;

it('returns zeros when no activities exist', function () {
    config()->set('app.display_timezone', 'Pacific/Auckland');

    $streaks = app(ActivityStreakService::class)->streaks(
        CarbonImmutable::parse('2026-11-21 10:00:00', 'Pacific/Auckland'),
    );

    expect($streaks)->toBe([
        'current_daily_streak' => 0,
        'longest_daily_streak' => 0,
        'current_weekly_streak' => 0,
        'longest_weekly_streak' => 0,
    ]);
});

it('computes current and longest daily and weekly streaks while ignoring excluded and post-cutoff activities', function () {
    config()->set('app.display_timezone', 'Pacific/Auckland');

    $service = app(ActivityStreakService::class);
    $today = CarbonImmutable::parse('2026-11-21 10:00:00', 'Pacific/Auckland'); // Saturday

    // Historical 5-day daily streak (Oct 1 -> Oct 5), with duplicate same-day session counted once
    foreach ([1, 2, 3, 4, 5] as $day) {
        Activity::factory()->create([
            'started_at_local' => CarbonImmutable::parse(sprintf('2026-10-%02d 07:00:00', $day)),
        ]);
    }
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-10-03 18:00:00'),
    ]);

    // Current 3-day daily streak ending yesterday (Nov 18, 19, 20) — still active via yesterday grace
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-18 07:00:00'),
    ]);
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-19 07:00:00'),
    ]);
    Activity::factory()->mountainBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
    ]);

    // Excluded activity on Nov 17 must NOT extend the current 3-day streak to 4
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-17 07:00:00'),
        'excluded_at' => CarbonImmutable::parse('2026-11-21 09:00:00'),
    ]);

    // Post-cutoff activity on Nov 22 must be ignored
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-22 07:00:00'),
    ]);

    // Previous 3 consecutive weeks before this week (Mon Nov 16):
    // Mon Nov 9, Mon Nov 2, Mon Oct 26 -> 4 consecutive weeks overall
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-10 07:00:00'),
    ]);
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-04 07:00:00'),
    ]);
    Activity::factory()->mountainBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-10-28 07:00:00'),
    ]);

    expect($service->streaks($today))->toBe([
        'current_daily_streak' => 3,
        'longest_daily_streak' => 5,
        'current_weekly_streak' => 4,
        'longest_weekly_streak' => 4,
    ]);
});

it('resets current daily streak after a two-day gap while preserving longest streak', function () {
    config()->set('app.display_timezone', 'Pacific/Auckland');

    foreach ([16, 17, 18] as $day) {
        Activity::factory()->create([
            'started_at_local' => CarbonImmutable::parse(sprintf('2026-11-%02d 07:00:00', $day)),
        ]);
    }

    // Reference is Nov 20 (two days after Nov 18): daily streak broken, weekly streak still active
    $streaks = app(ActivityStreakService::class)->streaks(
        CarbonImmutable::parse('2026-11-20 10:00:00', 'Pacific/Auckland'),
    );

    expect($streaks)->toBe([
        'current_daily_streak' => 0,
        'longest_daily_streak' => 3,
        'current_weekly_streak' => 1,
        'longest_weekly_streak' => 1,
    ]);
});

it('resolves both default now and UTC reference dates in the configured display timezone', function () {
    config()->set('app.display_timezone', 'Pacific/Auckland'); // UTC+13 in November

    // 2026-11-20 22:00 UTC is already 2026-11-21 11:00 in Pacific/Auckland
    $utcReference = CarbonImmutable::parse('2026-11-20 22:00:00', 'UTC');
    $this->travelTo($utcReference);

    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-21 06:30:00'),
    ]);
    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-20 06:30:00'),
    ]);

    $service = app(ActivityStreakService::class);

    // Passing null (now) and passing a UTC Carbon must both treat Nov 21 as today (2-day streak)
    expect($service->streaks())->toBe([
        'current_daily_streak' => 2,
        'longest_daily_streak' => 2,
        'current_weekly_streak' => 1,
        'longest_weekly_streak' => 1,
    ])->and($service->streaks($utcReference))->toBe([
        'current_daily_streak' => 2,
        'longest_daily_streak' => 2,
        'current_weekly_streak' => 1,
        'longest_weekly_streak' => 1,
    ]);
});
