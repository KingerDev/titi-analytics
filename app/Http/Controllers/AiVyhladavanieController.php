<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Services\AiSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Oplatí sa AI vo vyhľadávaní? Výpočty sú v AiSearch, rovnaké čísla dostáva aj TSV portál. */
class AiVyhladavanieController extends Controller
{
    use ResolvesPeriod;

    public function index(Request $request, AiSearch $search): Response
    {
        [$dateFrom, $dateTo] = $this->resolvePeriod($request);

        return Inertia::render('Vyhladavanie/Ai', [
            'obdobie' => ['date_from' => substr($dateFrom, 0, 10), 'date_to' => substr($dateTo, 0, 10)],
            ...$search->report($dateFrom, $dateTo),
        ]);
    }
}
