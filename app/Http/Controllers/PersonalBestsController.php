<?php

namespace App\Http\Controllers;

use App\Services\Records\PersonalBestsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalBestsController extends Controller
{
    public function index(Request $request, PersonalBestsService $service): Response
    {
        $rawYear = $request->query('year');
        $year = is_string($rawYear) && ctype_digit($rawYear) && strlen($rawYear) === 4
            ? (int) $rawYear
            : null;

        $rawSport = $request->query('sport');
        $sport = is_string($rawSport) && trim($rawSport) !== '' ? trim($rawSport) : null;

        return Inertia::render('Records/Index', $service->build($year, $sport));
    }
}
