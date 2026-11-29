<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ActivityStreamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $activity_id
 * @property array<int|string, mixed>|null $series
 * @property array<int|string, mixed>|null $polyline
 * @property array<int|string, mixed>|null $laps
 * @property array<int|string, mixed>|null $km_splits
 * @property array<int|string, mixed>|null $run_walk_segments
 * @property array<int|string, mixed>|null $jumps
 * @property array<int|string, mixed>|null $workout_intervals
 * @property array<int|string, mixed>|null $surface_segments
 * @property array<int|string, mixed>|null $trail_sections
 * @property array<int|string, mixed>|null $events
 * @property array<int|string, mixed>|null $devices
 * @property array<int|string, mixed>|null $weather_snapshots
 * @property int $parser_version
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Activity $activity
 */
class ActivityStream extends Model
{
    /** @use HasFactory<ActivityStreamFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'activity_id',
        'series',
        'polyline',
        'laps',
        'km_splits',
        'run_walk_segments',
        'jumps',
        'workout_intervals',
        'surface_segments',
        'trail_sections',
        'events',
        'devices',
        'weather_snapshots',
        'parser_version',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activity_id' => 'integer',
            'series' => 'array',
            'polyline' => 'array',
            'laps' => 'array',
            'km_splits' => 'array',
            'run_walk_segments' => 'array',
            'jumps' => 'array',
            'workout_intervals' => 'array',
            'surface_segments' => 'array',
            'trail_sections' => 'array',
            'events' => 'array',
            'devices' => 'array',
            'weather_snapshots' => 'array',
            'parser_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Activity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
