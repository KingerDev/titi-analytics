<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Http\Requests\AiFixedCostRequest;
use App\Http\Requests\AiOpenAiInvoiceRequest;
use App\Services\AiProfitability;
use App\Services\RescueHoldout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI – náklady a výnosy: koľko stojí chat, záchrana vyhľadávania, sprievodca a údržba
 * AI (presne z volaní OpenAI + fixné služby) a koľko zarobia objednávky, ku ktorým viedli.
 * Výpočty sú v AiProfitability; tu sa navyše spravujú fixné náklady a faktúry OpenAI.
 */
class AiRentabilitaController extends Controller
{
    use ResolvesPeriod;

    public function index(Request $request): Response
    {
        [$dateFrom, $dateTo] = $this->resolvePeriod($request);
        $rate = (float) config('analytics.usd_eur');
        $profitability = new AiProfitability($rate);
        $holdout = new RescueHoldout;
        $groups = Schema::hasColumn('titi_search_log', 'ai_holdout') ? $holdout->compare($dateFrom, $dateTo) : null;
        $costTables = Schema::hasTable('titi_ai_fixed_cost') && Schema::hasTable('titi_ai_openai_invoice');

        return Inertia::render('AiRentabilita/Index', [
            'obdobie' => ['date_from' => substr($dateFrom, 0, 10), 'date_to' => substr($dateTo, 0, 10)],
            'usdEur' => $rate,
            'pripravene' => [
                'chat' => Schema::hasColumn('ai_conversation_logs', 'ai_cost') && Schema::hasTable('titi_chat_order'),
                'naklady' => $costTables,
            ],
            ...$profitability->summary($dateFrom, $dateTo),
            'holdout' => $groups ? [...$groups, 'navyse' => $holdout->incrementalProfit($groups)] : null,
            'mesiace' => $profitability->months($dateTo),
            'fixneZoznam' => $costTables ? DB::table('titi_ai_fixed_cost')->orderBy('polozka')->orderByDesc('od')->get() : [],
        ]);
    }

    public function storeFixedCost(AiFixedCostRequest $request): RedirectResponse
    {
        DB::table('titi_ai_fixed_cost')->insert([
            ...$request->safe()->only(['polozka', 'suma', 'mena', 'od', 'do']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Fixný náklad uložený.');
    }

    public function destroyFixedCost(int $id): RedirectResponse
    {
        DB::table('titi_ai_fixed_cost')->where('id', $id)->delete();

        return back()->with('success', 'Fixný náklad zmazaný.');
    }

    public function storeInvoice(AiOpenAiInvoiceRequest $request): RedirectResponse
    {
        DB::table('titi_ai_openai_invoice')->updateOrInsert(
            ['mesiac' => $request->mesiac],
            ['suma_usd' => $request->suma_usd, 'created_at' => now(), 'updated_at' => now()],
        );

        return back()->with('success', 'Faktúra OpenAI uložená.');
    }
}
