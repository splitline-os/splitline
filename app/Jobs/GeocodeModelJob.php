<?php

namespace App\Jobs;

use App\Services\Geocoding\Exceptions\GeocodingUnavailableException;
use App\Services\Geocoding\ReverseGeocodingService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

abstract class GeocodeModelJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'geocode';

    /**
     * Fail after this many unhandled exceptions; provider cooldown releases do not count.
     */
    public int $maxExceptions = 3;

    public int $uniqueFor = 14400;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 30, 60, 120];

    public function __construct(
        public readonly bool $force = false,
    ) {
        $this->onQueue(self::QUEUE);
    }

    /**
     * Allow provider cooldown releases to keep retrying for a day instead of exhausting a fixed attempt count.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function uniqueId(): string
    {
        return sprintf('%s:%d:%s', $this->uniquePrefix(), $this->targetModelId(), $this->force ? '1' : '0');
    }

    /**
     * Execute the job.
     */
    public function handle(ReverseGeocodingService $service): void
    {
        try {
            $this->enrich($service);
        } catch (GeocodingUnavailableException $exception) {
            if ($this->job !== null) {
                $this->release($exception->retryAfterSeconds);

                return;
            }

            throw $exception;
        }
    }

    abstract protected function uniquePrefix(): string;

    abstract protected function targetModelId(): int;

    /**
     * @throws GeocodingUnavailableException
     */
    abstract protected function enrich(ReverseGeocodingService $service): void;
}
