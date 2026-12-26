<?php

namespace App\Services;

use App\Http\Controllers\LlmVisitsController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Predaj webu podľa zdroja návštevy, hlavne z AI (ChatGPT, Gemini, Perplexity…).
 *
 * E-shop (VisitAttributionService) zapisuje titi_visit = zdroj a vstupná stránka návštevy,
 * titi_visit_event = produkt / košík / pokladňa, titi_visit_order = objednávka a jej návšteva:
 * visit_key je posledný zdroj za 7 dní, ktorý nebol „priamo“, ai_visit_key posledná AI návšteva,
 * aj keď zákazník nakoniec prišiel inak.
 *
 * Objednávky: web (nie appka), zaplatené, mimo interných účtov, podľa dátumu objednávky.
 * Tržba a zisk sú bez DPH z riadkov objednávky.
 */
class AiSales
{
    /** Platba kartou nezaplatená alebo zlyhala – nie je to predaj. */
    private const UNPAID_STATUS = 1;

    private const UNKNOWN = 'unknown';

    public const CHANNELS = [
        'ai' => 'AI (ChatGPT, Gemini…)',
        'search' => 'Vyhľadávače',
        'paid' => 'Platená reklama',
        'social' => 'Sociálne siete',
        'email' => 'E-mail',
        'campaign' => 'Kampane (utm)',
        'referral' => 'Odkazy z iných webov',
        'direct' => 'Priamo',
        self::UNKNOWN => 'Neznámy zdroj',
    ];

    private const LIST_LIMIT = 100;

    private const TOP_LIMIT = 25;

    /** Pred nasadením e-shopu (SQL na produkcii) tabuľky ešte nie sú. */
    public function ready(): bool
    {
        return Schema::hasTable('titi_visit') && Schema::hasTable('titi_visit_event') && Schema::hasTable('titi_visit_order');
    }

    public function trackingSince(): ?string
    {
        return DB::table('titi_visit')->min('created_at');
    }

    /** @return array{ai_navstev: int, ai_objednavok: int, ai_trzba: float} */
    public function aiTotals(string $from, string $to): array
    {
        $orders = $this->orders($from, $to)->where('channel', 'ai');

        return [
            'ai_navstev' => DB::table('titi_visit')->where('channel', 'ai')->whereBetween('created_at', [$from, $to])->count(),
            'ai_objednavok' => $orders->count(),
            'ai_trzba' => round($orders->sum('trzba'), 2),
        ];
    }

    /** @return array<string, mixed> */
    public function report(string $from, string $to): array
    {
        $orders = $this->orders($from, $to);
        $visits = $this->visits($from, $to);
        $aiOrders = $orders->filter(fn ($order) => $order->channel === 'ai' || $order->ai_source !== null)->values();

        return [
            'suhrn' => $this->summary($orders, $visits),
            'kanaly' => $this->rows($visits, $orders, 'channel', self::CHANNELS),
            'nastroje' => $this->rows(
                $visits->where('channel', 'ai'),
                $orders->where('channel', 'ai'),
                'source',
                LlmVisitsController::SOURCE_LABELS
            ),
            'objednavky' => $this->orderList($aiOrders->take(self::LIST_LIMIT)),
            'vstupne' => $this->landingPages($from, $to, $orders->where('channel', 'ai')),
            'produkty' => $this->products($from, $to, $orders->where('channel', 'ai')),
        ];
    }

    /**
     * Mesiace od najnovšieho: návštevy z AI, objednávky a podiel na tržbách webu.
     *
     * @return list<array<string, mixed>>
     */
    public function months(string $from, string $to): array
    {
        $visits = DB::table('titi_visit')->whereBetween('created_at', [$from, $to])
            ->selectRaw("SUBSTR(created_at, 1, 7) as mesiac, COUNT(*) as navstev, SUM(CASE WHEN channel = 'ai' THEN 1 ELSE 0 END) as ai")
            ->groupBy('mesiac')->get()->keyBy('mesiac');
        $orders = $this->orders($from, $to)->groupBy(fn ($order) => substr($order->date_added, 0, 7));

        return $visits->keys()->merge($orders->keys())->unique()->sortDesc()->values()
            ->map(function (string $month) use ($visits, $orders) {
                $all = $orders->get($month, collect());
                $ai = $all->where('channel', 'ai');

                return [
                    'mesiac' => $month,
                    'navstev' => (int) ($visits[$month]->navstev ?? 0),
                    'ai_navstev' => (int) ($visits[$month]->ai ?? 0),
                    'objednavok' => $all->count(),
                    'ai_objednavok' => $ai->count(),
                    'ai_pomohla' => $this->assisted($all)->count(),
                    'ai_trzba' => round($ai->sum('trzba'), 2),
                    'ai_zisk' => round($ai->sum('zisk'), 2),
                    'podiel' => $this->percent($ai->sum('trzba'), $all->sum('trzba')),
                ];
            })->all();
    }

    /** Zaplatené objednávky webu so zdrojom, tržbou, ziskom a príznakom nového zákazníka. */
    private function orders(string $from, string $to): Collection
    {
        $base = fn () => DB::table('titi_order as o')
            ->whereBetween('o.date_added', [$from, $to])
            ->where('o.is_app_order', 0)
            ->where('o.order_status_id', '!=', self::UNPAID_STATUS)
            ->whereNotIn('o.customer_id', config('analytics.excluded_customer_ids', []));

        $sums = $base()->join('titi_order_product as op', 'op.order_id', '=', 'o.order_id')
            ->selectRaw('o.order_id, SUM(op.total) as trzba, SUM(op.zisk_bdph) as zisk')
            ->groupBy('o.order_id')->get()->keyBy('order_id');

        $orders = $base()
            ->leftJoin('titi_visit_order as vo', 'vo.order_id', '=', 'o.order_id')
            ->leftJoin('titi_visit as v', 'v.visit_key', '=', 'vo.visit_key')
            ->leftJoin('titi_visit as a', 'a.visit_key', '=', 'vo.ai_visit_key')
            ->orderByDesc('o.order_id')
            ->get([
                'o.order_id', 'o.date_added', 'o.email', 'v.channel', 'v.source', 'v.landing_path',
                'a.source as ai_source', 'a.landing_path as ai_landing', 'a.created_at as ai_at',
            ]);

        $firstOrders = DB::table('titi_order')
            ->whereIn(DB::raw('LOWER(email)'), $orders->pluck('email')->filter()->map(fn ($email) => mb_strtolower($email))->unique()->values())
            ->where('order_status_id', '!=', self::UNPAID_STATUS)
            ->selectRaw('LOWER(email) as mail, MIN(order_id) as prva')
            ->groupBy('mail')->pluck('prva', 'mail');

        return $orders->each(function ($order) use ($sums, $firstOrders) {
            $order->channel ??= self::UNKNOWN;
            $order->trzba = (float) ($sums[$order->order_id]->trzba ?? 0);
            $order->zisk = (float) ($sums[$order->order_id]->zisk ?? 0);
            $order->novy = (int) ($firstOrders[mb_strtolower((string) $order->email)] ?? 0) === (int) $order->order_id;
        });
    }

    /** Návštevy po zdrojoch s počtom tých, ktoré došli k produktu, do košíka a do pokladne. */
    private function visits(string $from, string $to): Collection
    {
        $steps = DB::table('titi_visit_event as e')
            ->join('titi_visit as v', 'v.visit_key', '=', 'e.visit_key')
            ->whereBetween('v.created_at', [$from, $to])
            ->selectRaw('v.channel, v.source, e.action, COUNT(DISTINCT e.visit_key) as navstev')
            ->groupBy('v.channel', 'v.source', 'e.action')
            ->get()
            ->groupBy(fn ($row) => $row->channel.'|'.$row->source);

        return DB::table('titi_visit')->whereBetween('created_at', [$from, $to])
            ->selectRaw("channel, source, COUNT(*) as navstev, SUM(pages) as stran, SUM(CASE WHEN device = 'desktop' THEN 0 ELSE 1 END) as mobil")
            ->groupBy('channel', 'source')
            ->get()
            ->each(function ($row) use ($steps) {
                $actions = $steps->get($row->channel.'|'.$row->source, collect())->pluck('navstev', 'action');
                foreach (['product', 'cart', 'checkout'] as $action) {
                    $row->{$action} = (int) ($actions[$action] ?? 0);
                }
            });
    }

    /** @return array<string, mixed> */
    private function summary(Collection $orders, Collection $visits): array
    {
        $ai = $orders->where('channel', 'ai');
        $others = $orders->where('channel', '!=', 'ai');
        $aiVisits = (int) $visits->where('channel', 'ai')->sum('navstev');
        $otherVisits = (int) $visits->where('channel', '!=', 'ai')->sum('navstev');
        $assisted = $this->assisted($orders);

        return [
            'ai_navstev' => $aiVisits,
            'navstev' => $aiVisits + $otherVisits,
            'ai_objednavok' => $ai->count(),
            'objednavok' => $orders->count(),
            'bez_zdroja' => $orders->where('channel', self::UNKNOWN)->count(),
            'ai_trzba' => round($ai->sum('trzba'), 2),
            'ai_zisk' => round($ai->sum('zisk'), 2),
            'trzba' => round($orders->sum('trzba'), 2),
            'podiel_trzieb' => $this->percent($ai->sum('trzba'), $orders->sum('trzba')),
            'podiel_navstev' => $this->percent($aiVisits, $aiVisits + $otherVisits),
            'pomohla_objednavok' => $assisted->count(),
            'pomohla_trzba' => round($assisted->sum('trzba'), 2),
            'konverzia_ai' => $this->percent($ai->count(), $aiVisits),
            'konverzia_ostatne' => $this->percent($others->where('channel', '!=', self::UNKNOWN)->count(), $otherVisits),
            'priemer_ai' => $ai->isEmpty() ? null : round($ai->avg('trzba'), 2),
            'priemer_ostatne' => $others->isEmpty() ? null : round($others->avg('trzba'), 2),
        ];
    }

    /** Objednávky, ktoré majú iný zdroj, ale zákazník bol za 7 dní predtým aj z AI. */
    private function assisted(Collection $orders): Collection
    {
        return $orders->filter(fn ($order) => $order->channel !== 'ai' && $order->ai_source !== null);
    }

    /**
     * Riadok na kanál alebo AI nástroj, podľa tržby a potom návštev.
     *
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $visits, Collection $orders, string $field, array $labels): array
    {
        $total = $orders->sum('trzba');
        $visits = $visits->groupBy($field);
        $orders = $orders->groupBy($field);

        return $visits->keys()->merge($orders->keys())->unique()
            ->map(function (string $key) use ($visits, $orders, $labels, $total) {
                $group = $visits->get($key, collect());
                $sold = $orders->get($key, collect());
                $count = (int) $group->sum('navstev');

                return [
                    'key' => $key,
                    'label' => $labels[$key] ?? $key,
                    'navstev' => $count,
                    'stran' => $count ? round($group->sum('stran') / $count, 1) : null,
                    'mobil' => $this->percent($group->sum('mobil'), $count),
                    'produkt' => (int) $group->sum('product'),
                    'kosik' => (int) $group->sum('cart'),
                    'pokladna' => (int) $group->sum('checkout'),
                    'objednavok' => $sold->count(),
                    'konverzia' => $this->percent($sold->count(), $count),
                    'trzba' => round($sold->sum('trzba'), 2),
                    'podiel' => $this->percent($sold->sum('trzba'), $total),
                    'zisk' => round($sold->sum('zisk'), 2),
                    'priemer' => $sold->isEmpty() ? null : round($sold->avg('trzba'), 2),
                    'novi' => $this->percent($sold->where('novy', true)->count(), $sold->count()),
                ];
            })
            ->sortBy([['trzba', 'desc'], ['navstev', 'desc']])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function orderList(Collection $orders): array
    {
        $products = DB::table('titi_order_product')->whereIn('order_id', $orders->pluck('order_id'))
            ->get(['order_id', 'name'])->groupBy('order_id');

        return $orders->map(fn ($order) => [
            'order_id' => $order->order_id,
            'datum' => $order->date_added,
            'nastroj' => LlmVisitsController::SOURCE_LABELS[$order->ai_source ?? $order->source] ?? ($order->ai_source ?? $order->source),
            'priamo' => $order->channel === 'ai',
            'zdroj' => self::CHANNELS[$order->channel] ?? $order->channel,
            'vstup' => rawurldecode($order->ai_landing ?? $order->landing_path ?? ''),
            'hodin' => $order->ai_at ? (int) round((strtotime($order->date_added) - strtotime($order->ai_at)) / 3600) : null,
            'produkty' => $products->get($order->order_id, collect())->pluck('name')->unique()->values()->all(),
            'trzba' => round($order->trzba, 2),
            'zisk' => round($order->zisk, 2),
            'novy' => $order->novy,
        ])->values()->all();
    }

    /** Kam AI ľudí posiela a čo z toho bolo. */
    private function landingPages(string $from, string $to, Collection $aiOrders): array
    {
        $orders = $aiOrders->groupBy('landing_path');

        return DB::table('titi_visit as v')
            ->leftJoin('titi_visit_event as e', function ($join) {
                $join->on('e.visit_key', '=', 'v.visit_key')->where('e.action', 'cart');
            })
            ->whereBetween('v.created_at', [$from, $to])
            ->where('v.channel', 'ai')
            ->selectRaw('v.landing_path, COUNT(DISTINCT v.visit_key) as navstev, COUNT(DISTINCT e.visit_key) as kosik, MAX(v.landing_status) as stav')
            ->groupBy('v.landing_path')
            ->orderByDesc('navstev')
            ->limit(self::TOP_LIMIT)
            ->get()
            ->map(fn ($row) => [
                'path' => rawurldecode($row->landing_path),
                'navstev' => (int) $row->navstev,
                'kosik' => (int) $row->kosik,
                'objednavok' => $orders->get($row->landing_path, collect())->count(),
                'trzba' => round($orders->get($row->landing_path, collect())->sum('trzba'), 2),
                'chyba' => (int) $row->stav >= 400,
            ])->all();
    }

    /** Produkty, ktoré si ľudia z AI pozreli, dali do košíka a kúpili. */
    private function products(string $from, string $to, Collection $aiOrders): array
    {
        $interest = DB::table('titi_visit_event as e')
            ->join('titi_visit as v', 'v.visit_key', '=', 'e.visit_key')
            ->whereBetween('v.created_at', [$from, $to])
            ->where('v.channel', 'ai')
            ->where('e.product_id', '>', 0)
            ->selectRaw("e.product_id, SUM(CASE WHEN e.action = 'product' THEN 1 ELSE 0 END) as pozrelo, SUM(CASE WHEN e.action = 'cart' THEN 1 ELSE 0 END) as kosik")
            ->groupBy('e.product_id')->get()->keyBy('product_id');

        $sold = DB::table('titi_order_product')->whereIn('order_id', $aiOrders->pluck('order_id'))
            ->selectRaw('product_id, SUM(quantity) as kusov, SUM(total) as trzba')
            ->groupBy('product_id')->get()->keyBy('product_id');

        $rows = $interest->keys()->merge($sold->keys())->unique()
            ->map(fn ($id) => [
                'product_id' => (int) $id,
                'pozrelo' => (int) ($interest[$id]->pozrelo ?? 0),
                'kosik' => (int) ($interest[$id]->kosik ?? 0),
                'kusov' => (int) ($sold[$id]->kusov ?? 0),
                'trzba' => round((float) ($sold[$id]->trzba ?? 0), 2),
            ])
            ->sortBy([['trzba', 'desc'], ['kosik', 'desc'], ['pozrelo', 'desc']])
            ->take(self::TOP_LIMIT)->values();

        $names = DB::table('titi_product_description')->whereIn('product_id', $rows->pluck('product_id'))->pluck('name', 'product_id');

        return $rows->map(fn ($row) => [...$row, 'nazov' => $names[$row['product_id']] ?? '#'.$row['product_id']])->all();
    }

    private function percent(float|int $part, float|int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }
}
