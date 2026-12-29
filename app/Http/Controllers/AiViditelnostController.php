<?php

namespace App\Http\Controllers;

use App\Http\Requests\AiVisibilityQuestionRequest;
use App\Services\AiVisibility;
use App\Services\AiVisibilityMeasurement;
use App\Services\AiVisibilityQuestions;
use App\Services\AiVisibilityReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Či nás AI nástroje odporúčajú: raz týždenne stále a variabilné otázky zákazníkov, koho AI spomenie a odkiaľ čerpá. */
class AiViditelnostController extends Controller
{
    public function __construct(private AiVisibilityQuestions $questions) {}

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
            'otazky' => [
                'ready' => $this->questions->ready(),
                'stalych' => count($this->questions->stable()),
                'variabilne' => $this->questions->variable(),
                'limit' => config('ai_visibility.variable_limit'),
            ],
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

    public function pridatOtazku(AiVisibilityQuestionRequest $request): RedirectResponse
    {
        $this->questions->add($request->validated('otazka'), $request->validated('tema'));

        return back();
    }

    public function zapnutOtazku(int $id): RedirectResponse
    {
        if ($this->questions->full()) {
            throw ValidationException::withMessages(['otazka' => AiVisibilityQuestionRequest::fullMessage()]);
        }
        $this->questions->setActive($id, true);

        return back();
    }

    public function vypnutOtazku(int $id): RedirectResponse
    {
        $this->questions->remove($id);

        return back();
    }
}
