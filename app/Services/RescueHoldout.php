<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Kontrolná skupina záchrany vyhľadávania (e-shop TITI_AI_HOLDOUT): časť návštevníkov
 * s prázdnym hľadaním AI výsledky nevidí. Rozdiel v zisku na návštevníka je predaj,
 * ktorý AI naozaj pridá – nielen presunie z inej cesty. Používa ju stránka AI vo
 * vyhľadávaní aj AI – náklady a výnosy.
 */
class RescueHoldout
{
    /** Platba kartou nezaplatená alebo zlyhala – nie je to predaj. */
    private const UNPAID_STATUS = 1;

    private const WINDOW_DAYS = 7;

    /**
     * Kontrolná skupina: návštevníci s prázdnym hľadaním s AI vs. bez AI (holdout) – koľkí
     * do 7 dní od prvého prázdneho hľadania objednali čokoľvek a aký zisk priniesli.
     * Null, kým holdout nebežal (ai_holdout je všade null).
     */
    public function compare(string $dateFrom, string $dateTo): ?array
    {
        $visitors = DB::table('titi_search_log')
            ->whereBetween('created_at', [$dateFrom, $dateTo])
            ->where('results_count', 0)
            ->whereNotNull('ai_holdout')
            ->whereNotNull('visitor_id')
            ->selectRaw('visitor_id, MAX(ai_holdout) as holdout, MIN(created_at) as prve')
            ->groupBy('visitor_id')
            ->get();

        if ($visitors->isEmpty()) {
            return null;
        }

        $orders = $visitors->pluck('visitor_id')->chunk(1000)->flatMap(fn ($chunk) => DB::table('titi_visitor_order as vo')
            ->join('titi_order as o', 'o.order_id', '=', 'vo.order_id')
            ->leftJoin('titi_order_product as op', 'op.order_id', '=', 'vo.order_id')
            ->whereIn('vo.visitor_id', $chunk->all())
            ->where('o.order_status_id', '!=', self::UNPAID_STATUS)
            ->whereNotIn('o.customer_id', config('analytics.excluded_customer_ids', []))
            ->selectRaw('vo.visitor_id, vo.order_id, vo.created_at, COALESCE(SUM(op.zisk_bdph), 0) as zisk')
            ->groupBy('vo.visitor_id', 'vo.order_id', 'vo.created_at')
            ->get()
        )->groupBy('visitor_id');

        $groups = ['ai' => ['navstevnikov' => 0, 'objednali' => 0, 'zisk' => 0.0], 'bez_ai' => ['navstevnikov' => 0, 'objednali' => 0, 'zisk' => 0.0]];
        foreach ($visitors as $visitor) {
            $group = (int) $visitor->holdout === 1 ? 'bez_ai' : 'ai';
            $until = date('Y-m-d H:i:s', strtotime($visitor->prve.' +'.self::WINDOW_DAYS.' days'));
            $after = collect($orders[$visitor->visitor_id] ?? [])
                ->filter(fn ($o) => $o->created_at >= $visitor->prve && $o->created_at <= $until);

            $groups[$group]['navstevnikov']++;
            $groups[$group]['objednali'] += $after->isNotEmpty() ? 1 : 0;
            $groups[$group]['zisk'] += (float) $after->sum('zisk');
        }

        foreach ($groups as &$g) {
            $g['konverzia'] = $g['navstevnikov'] ? round($g['objednali'] / $g['navstevnikov'] * 100, 1) : null;
            $g['zisk_na_navstevnika'] = $g['navstevnikov'] ? round($g['zisk'] / $g['navstevnikov'], 2) : null;
            $g['zisk'] = round($g['zisk'], 2);
        }

        return $groups;
    }

    /**
     * Zisk, ktorý AI pridala navyše: (zisk na návštevníka s AI − bez AI) × návštevníci s AI.
     * Null, kým kontrolná skupina nemá aspoň pár návštevníkov v oboch skupinách.
     */
    public function incrementalProfit(?array $groups): ?float
    {
        if (! $groups || ! $groups['ai']['navstevnikov'] || ! $groups['bez_ai']['navstevnikov']) {
            return null;
        }

        $perVisitor = $groups['ai']['zisk'] / $groups['ai']['navstevnikov'] - $groups['bez_ai']['zisk'] / $groups['bez_ai']['navstevnikov'];

        return round($perVisitor * $groups['ai']['navstevnikov'], 2);
    }
}
