<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Services\AiCrawlers;
use App\Services\AiSales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/** Koľko predáva AI: podiel na tržbách, objednávky, porovnanie so zvyškom webu a čo AI roboty čítajú. */
class AiPredajController extends Controller
{
    use ResolvesPeriod;

    private const MONTHS = 6;

    public function index(Request $request, AiSales $sales, AiCrawlers $crawlers): Response
    {
        [$dateFrom, $dateTo] = $this->resolvePeriod($request);

        // Pred nasadením e-shopu (SQL na produkcii) tabuľky ešte nie sú; roboty sa zapisujú už dávno.
        $ready = Schema::hasTable('titi_visit') && Schema::hasTable('titi_visit_event') && Schema::hasTable('titi_visit_order');
        $since = $ready ? $sales->trackingSince() : null;

        return Inertia::render('AiPredaj/Index', [
            'ready' => $ready,
            'obdobie' => ['date_from' => substr($dateFrom, 0, 10), 'date_to' => substr($dateTo, 0, 10)],
            'meranieOd' => $since,
            // Objednávky spred merania zdroj nemajú a podiel AI by umelo znížili.
            'predaj' => $since ? $sales->report(max($dateFrom, $since), $dateTo) : null,
            'mesiace' => $since ? $sales->months(max($this->monthsFrom($dateTo), $since), $dateTo) : [],
            'crawlery' => $crawlers->report($dateFrom, $dateTo),
        ]);
    }

    private function monthsFrom(string $dateTo): string
    {
        return date('Y-m-01 00:00:00', strtotime(substr($dateTo, 0, 7).'-01 -'.(self::MONTHS - 1).' months'));
    }
}
