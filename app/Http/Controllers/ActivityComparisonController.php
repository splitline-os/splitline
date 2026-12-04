<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompareActivitiesRequest;
use App\Http\Requests\CompareCandidatesRequest;
use App\Services\Activities\ActivityComparisonCandidateService;
use App\Services\Activities\ActivityComparisonService;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class ActivityComparisonController extends Controller
{
    public function __construct(
        private readonly ActivityComparisonService $comparisonService,
        private readonly ActivityComparisonCandidateService $candidateService,
    ) {}

    public function index(CompareActivitiesRequest $request): Response
    {
        return Inertia::render(
            'Activities/Compare',
            $this->comparisonService->compare(
                $request->activityIds(),
                $request->align(),
                $request->effort(),
            ),
        );
    }

    public function candidates(CompareCandidatesRequest $request): JsonResponse
    {
        return response()->json(
            $this->candidateService->search($request->filters()),
        );
    }
}
