<?php

namespace App\Http\Controllers;

use App\Services\AiVisibility;
use App\Services\AiVisibilityMeasurement;
use App\Services\AiVisibilityReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Či nás AI nástroje odporúčajú: 51 otázok zákazníkov raz týždenne, koho AI spomenie a odkiaľ čerpá. */
class AiViditelnostController extends Controller
{
    public function index(Request $request, AiVisibility $visibility, AiVisibilityMeasurement $measurement, AiVisibilityReport $report): Response
    {
        $ready = $measurement->ready();
        $dates = $ready ? $report->measurements() : [];
        $selected = array_search($request->query('datum'), $dates, true) ?: 0;
        $date = $dates[$selected] ?? null;

        return Inertia::render('AiViditelnost/Index', [
            'ready' => $ready,
            'configured' => $visibility->configured(),
            'nastroje' => AiVisibility::ENGINES,
            'merania' => $dates,
            'datum' => $date,
            'vysledky' => $date === null ? null : $report->report($date, $dates[$selected + 1] ?? null),
            'tyzdne' => $date === null ? [] : $report->weeks($dates),
        ]);
    }

    public function odpovede(Request $request, AiVisibilityMeasurement $measurement, AiVisibilityReport $report): JsonResponse
    {
        ['datum' => $date, 'otazka' => $question] = $request->validate([
            'datum' => ['required', 'date_format:Y-m-d'],
            'otazka' => ['required', 'integer', 'min:1'],
        ]);
        abort_unless($measurement->ready(), 404);

        return response()->json($report->answers($date, (int) $question));
    }
}
