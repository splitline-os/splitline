<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Services\Mcp\AthleteStateService;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('athlete-profile')]
#[Description('Athlete physiological profile in canonical metric units: per-sport heart-rate zones and LTHR, latest VO2 max by sport, latest full body composition and weight goal, fitness age, and recent outdoor sweat loss rate (ml/hour).')]
#[Uri('splitline://athlete/profile')]
#[MimeType('application/json')]
#[Cacheable(ttlMs: 60_000)]
class AthleteProfileResource extends Resource
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AthleteStateService $athleteState,
    ) {}

    public function handle(): Response
    {
        $payload = $this->athleteState->profile();

        return Response::text(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
