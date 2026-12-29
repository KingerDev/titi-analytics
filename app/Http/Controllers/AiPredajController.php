<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Services\AiReports;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Koľko predáva AI: podiel na tržbách, objednávky, cesta ľudí z AI po webe a čo AI roboty čítajú. */
class AiPredajController extends Controller
{
    use ResolvesPeriod;

    public function index(Request $request, AiReports $reports): Response
    {
        [$dateFrom, $dateTo] = $this->resolvePeriod($request);

        return Inertia::render('AiPredaj/Index', [
            'obdobie' => ['date_from' => substr($dateFrom, 0, 10), 'date_to' => substr($dateTo, 0, 10)],
            ...$reports->sales($dateFrom, $dateTo),
        ]);
    }
}
