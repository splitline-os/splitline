<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SleepRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $provider
 * @property string $calendar_date
 * @property int|null $sleep_seconds
 * @property int|null $deep_seconds
 * @property int|null $light_seconds
 * @property int|null $rem_seconds
 * @property int|null $awake_seconds
 * @property int|null $nap_seconds
 * @property CarbonImmutable|null $sleep_start_local
 * @property CarbonImmutable|null $sleep_end_local
 * @property int|null $sleep_score
 * @property int|null $sleep_need_minutes
 * @property int|null $next_sleep_need_minutes
 * @property array<int|string, mixed>|null $raw_payload
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SleepRecord extends Model
{
    /** @use HasFactory<SleepRecordFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'calendar_date',
        'sleep_seconds',
        'deep_seconds',
        'light_seconds',
        'rem_seconds',
        'awake_seconds',
        'nap_seconds',
        'sleep_start_local',
        'sleep_end_local',
        'sleep_score',
        'sleep_need_minutes',
        'next_sleep_need_minutes',
        'raw_payload',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sleep_seconds' => 'integer',
            'deep_seconds' => 'integer',
            'light_seconds' => 'integer',
            'rem_seconds' => 'integer',
            'awake_seconds' => 'integer',
            'nap_seconds' => 'integer',
            'sleep_start_local' => 'immutable_datetime',
            'sleep_end_local' => 'immutable_datetime',
            'sleep_score' => 'integer',
            'sleep_need_minutes' => 'integer',
            'next_sleep_need_minutes' => 'integer',
            'raw_payload' => 'array',
        ];
    }

    /**
     * Compute sleep efficiency percentage: sleep / (sleep + awake) * 100.
     * Returns null when either sleep_seconds or awake_seconds is missing/negative or the total
     * time in bed (sleep + awake) is <= 0, so missing wake data never produces a misleading
     * 100.0% score while a 0-sleep night with recorded awake time returns 0.0%.
     */
    public function efficiencyPct(): ?float
    {
        if (
            $this->sleep_seconds === null
            || $this->sleep_seconds < 0
            || $this->awake_seconds === null
            || $this->awake_seconds < 0
        ) {
            return null;
        }

        $denominator = $this->sleep_seconds + $this->awake_seconds;

        if ($denominator <= 0) {
            return null;
        }

        return round(($this->sleep_seconds / $denominator) * 100.0, 1);
    }

    /**
     * Extract Garmin's overall sleep quality qualifier (e.g. EXCELLENT, GOOD, FAIR, POOR) from the raw payload.
     */
    public function qualityQualifier(): ?string
    {
        $payload = $this->raw_payload;

        if (! is_array($payload)) {
            return null;
        }

        $dto = isset($payload['dailySleepDTO']) && is_array($payload['dailySleepDTO'])
            ? $payload['dailySleepDTO']
            : $payload;

        $sleepScores = $dto['sleepScores'] ?? $payload['sleepScores'] ?? null;

        if (! is_array($sleepScores)) {
            return null;
        }

        $overall = $sleepScores['overall'] ?? null;

        if (! is_array($overall)) {
            return null;
        }

        $qualifier = $overall['qualifierKey'] ?? null;

        if (! is_string($qualifier) || trim($qualifier) === '') {
            return null;
        }

        return strtoupper(trim($qualifier));
    }
}
