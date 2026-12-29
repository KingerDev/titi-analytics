<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Náklady a výnosy AI funkcií e-shopu za obdobie.
 *
 * Náklady (USD → EUR kurzom analytics.usd_eur):
 * - chat: ai_conversation_logs.ai_cost – presná cena ťahu od agenta
 * - záchrana vyhľadávania: titi_search_log.ai_cost
 * - sprievodca: len embeddingy (~0,0000001 $ za krok), nezapisuje sa
 * - údržba: titi_ai_usage_log (nočná synchronizácia, doplnky popisov, kontrolné otázky)
 * - kontrola recenzií: titi_product_review.ai_cost – patrí k údržbe, objednávky neprináša
 * - fixné: titi_ai_fixed_cost, mesačná suma rozpočítaná na dni obdobia
 *
 * Výnosy = zaplatené objednávky mimo interných účtov, tržba a zisk bez DPH:
 * - chat: titi_chat_order (do 7 dní po kliku v chate, podľa zákazníka)
 * - záchrana / sprievodca: titi_search_order (source ai / guide)
 * Pripisuje sa k obdobiu ťahu chatu / hľadania, z ktorého zákazník prišiel. Je to horná
 * hranica – časť by sa predala aj bez AI; skutočný prínos záchrany ukáže kontrolná skupina.
 */
class AiProfitability
{
    /** Platba kartou nezaplatená alebo zlyhala – nie je to predaj. */
    private const UNPAID_STATUS = 1;

    public const FEATURES = [
        'chat' => 'AI chat',
        'zachrana' => 'Záchrana vyhľadávania',
        'sprievodca' => 'Sprievodca nákupom',
    ];

    public const MAINTENANCE_JOBS = [
        'product_sync' => 'Nočná aktualizácia produktov',
        'category_sync' => 'Aktualizácia kategórií',
        'enrichment' => 'Doplnky popisov (AI)',
        'quality_check' => 'Kontrolné otázky chatu',
        'compare_providers' => 'Porovnanie modelov chatu',
        'review_moderation' => 'Kontrola recenzií',
    ];

    public function __construct(private float $usdEur) {}

    /**
     * Premenlivé náklady v USD po funkciách a údržba po úlohách.
     *
     * @return array{chat: float, zachrana: float, sprievodca: float, udrzba: array<string, float>}
     */
    public function variableCostsUsd(string $from, string $to): array
    {
        $chat = Schema::hasColumn('ai_conversation_logs', 'ai_cost')
            ? (float) DB::table('ai_conversation_logs')->whereBetween('created_at', [$from, $to])->sum('ai_cost')
            : 0.0;

        $rescue = Schema::hasTable('titi_search_log')
            ? (float) DB::table('titi_search_log')->whereBetween('created_at', [$from, $to])->sum('ai_cost')
            : 0.0;

        $maintenance = Schema::hasTable('titi_ai_usage_log')
            ? DB::table('titi_ai_usage_log')->whereBetween('created_at', [$from, $to])
                ->selectRaw('job, SUM(cost_usd) as naklady')->groupBy('job')
                ->pluck('naklady', 'job')->map(fn ($v) => (float) $v)->all()
            : [];

        $reviews = Schema::hasColumn('titi_product_review', 'ai_cost')
            ? (float) DB::table('titi_product_review')->whereBetween('created_at', [$from, $to])->sum('ai_cost')
            : 0.0;
        if ($reviews > 0) {
            $maintenance['review_moderation'] = $reviews;
        }

        return ['chat' => $chat, 'zachrana' => $rescue, 'sprievodca' => 0.0, 'udrzba' => $maintenance];
    }

    /**
     * @return array<string, array{objednavok: int, trzba: float, zisk: float}>
     */
    public function revenue(string $from, string $to): array
    {
        $empty = ['objednavok' => 0, 'trzba' => 0.0, 'zisk' => 0.0];
        $out = array_fill_keys(array_keys(self::FEATURES), $empty);

        if (Schema::hasTable('titi_chat_order')) {
            $out['chat'] = $this->sums($this->paid(DB::table('titi_chat_order as so')
                ->join('ai_conversation_logs as l', 'l.id', '=', 'so.conversation_log_id'), $from, $to));
        }

        if (Schema::hasTable('titi_search_order')) {
            foreach (['zachrana' => 'ai', 'sprievodca' => 'guide'] as $feature => $source) {
                $out[$feature] = $this->sums($this->paid(DB::table('titi_search_order as so')
                    ->join('titi_search_log as l', 'l.id', '=', 'so.search_log_id')
                    ->where('so.source', $source), $from, $to));
            }
        }

        return $out;
    }

    /**
     * Fixné náklady v EUR rozpočítané na dni obdobia (mesačná suma × dni v období / dni v mesiaci).
     *
     * @return array<string, float> položka → EUR
     */
    public function fixedCostsEur(string $from, string $to): array
    {
        if (! Schema::hasTable('titi_ai_fixed_cost')) {
            return [];
        }

        $periodStart = strtotime(substr($from, 0, 10));
        $periodEnd = strtotime(substr($to, 0, 10));
        $out = [];

        foreach (DB::table('titi_ai_fixed_cost')->get() as $cost) {
            $amount = (float) $cost->suma * ($cost->mena === 'USD' ? $this->usdEur : 1.0);
            $share = 0.0;

            for ($month = strtotime(date('Y-m-01', $periodStart)); $month <= $periodEnd; $month = strtotime('+1 month', $month)) {
                $key = date('Y-m', $month);
                if ($key < $cost->od || ($cost->do && $key > $cost->do)) {
                    continue;
                }
                $daysInMonth = (int) date('t', $month);
                $first = max($month, $periodStart);
                $last = min(strtotime(date('Y-m-t', $month)), $periodEnd);
                $share += $amount * (intdiv($last - $first, 86400) + 1) / $daysInMonth;
            }

            if ($share > 0) {
                $out[$cost->polozka] = round(($out[$cost->polozka] ?? 0) + $share, 2);
            }
        }

        return $out;
    }

    /**
     * Celý prehľad obdobia: riadky po funkciách, údržba, fixné náklady a súčty (EUR).
     *
     * @return array<string, mixed>
     */
    public function summary(string $from, string $to): array
    {
        $costs = $this->variableCostsUsd($from, $to);
        $revenue = $this->revenue($from, $to);

        $rows = [];
        foreach (self::FEATURES as $key => $label) {
            $cost = round($costs[$key] * $this->usdEur, 2);
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'naklady' => $cost,
                'naklady_usd' => round($costs[$key], 4),
                ...$revenue[$key],
                'bilancia' => round($revenue[$key]['zisk'] - $cost, 2),
            ];
        }

        $maintenance = collect($costs['udrzba'])
            ->map(fn ($usd, $job) => ['job' => $job, 'label' => self::MAINTENANCE_JOBS[$job] ?? $job, 'naklady' => round($usd * $this->usdEur, 2), 'naklady_usd' => round($usd, 4)])
            ->values()->all();
        $fixed = collect($this->fixedCostsEur($from, $to))
            ->map(fn ($eur, $item) => ['polozka' => $item, 'naklady' => $eur])->values()->all();

        $totalCost = round(collect($rows)->sum('naklady') + collect($maintenance)->sum('naklady') + collect($fixed)->sum('naklady'), 2);
        $totalProfit = round(collect($rows)->sum('zisk'), 2);

        return [
            'funkcie' => $rows,
            'udrzba' => $maintenance,
            'fixne' => $fixed,
            'spolu' => [
                'naklady' => $totalCost,
                'trzba' => round(collect($rows)->sum('trzba'), 2),
                'zisk' => $totalProfit,
                'bilancia' => round($totalProfit - $totalCost, 2),
                'zisk_na_euro' => $totalCost > 0 ? round($totalProfit / $totalCost, 2) : null,
            ],
        ];
    }

    /**
     * Posledné mesiace: náklady spolu, zapísané náklady OpenAI vs. faktúra (USD), zisk, bilancia.
     *
     * @return list<array<string, mixed>>
     */
    public function months(string $dateTo, int $count = 6): array
    {
        $invoices = Schema::hasTable('titi_ai_openai_invoice')
            ? DB::table('titi_ai_openai_invoice')->pluck('suma_usd', 'mesiac')
            : collect();

        $out = [];
        $start = strtotime(substr($dateTo, 0, 7).'-01');
        for ($i = 0; $i < $count; $i++) {
            $month = strtotime("-{$i} months", $start);
            $from = date('Y-m-01 00:00:00', $month);
            $to = min(date('Y-m-t 23:59:59', $month), $dateTo);

            $summary = $this->summary($from, $to);
            $costs = $this->variableCostsUsd($from, $to);
            $recordedUsd = round($costs['chat'] + $costs['zachrana'] + array_sum($costs['udrzba']), 2);
            $invoice = $invoices[date('Y-m', $month)] ?? null;

            $out[] = [
                'mesiac' => date('Y-m', $month),
                'naklady' => $summary['spolu']['naklady'],
                'fixne' => round(collect($summary['fixne'])->sum('naklady'), 2),
                'openai_zapisane_usd' => $recordedUsd,
                'openai_faktura_usd' => $invoice !== null ? (float) $invoice : null,
                'rozdiel_usd' => $invoice !== null ? round((float) $invoice - $recordedUsd, 2) : null,
                'zisk' => $summary['spolu']['zisk'],
                'bilancia' => $summary['spolu']['bilancia'],
            ];
        }

        return $out;
    }

    private function paid($query, string $from, string $to)
    {
        return $query->join('titi_order as o', 'o.order_id', '=', 'so.order_id')
            ->whereBetween('l.created_at', [$from, $to])
            ->where('o.order_status_id', '!=', self::UNPAID_STATUS)
            ->whereNotIn('o.customer_id', config('analytics.excluded_customer_ids', []));
    }

    /**
     * @return array{objednavok: int, trzba: float, zisk: float}
     */
    private function sums($query): array
    {
        $row = $query->selectRaw('COUNT(DISTINCT so.order_id) as objednavok, SUM(so.total) as trzba, SUM(so.zisk) as zisk')->first();

        return [
            'objednavok' => (int) ($row->objednavok ?? 0),
            'trzba' => round((float) ($row->trzba ?? 0), 2),
            'zisk' => round((float) ($row->zisk ?? 0), 2),
        ];
    }
}
