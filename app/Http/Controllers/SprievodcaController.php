<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Sprievodca nákupom (e-shop /sprievodca): využíva ho niekto a zarába?
 *
 * E-shop zapisuje do titi_search_event so source = guide: show = karta sprievodcu sa ukázala
 * nad výsledkami hľadania, open = zákazník ju otvoril, cart = produkt zo sprievodcu v košíku.
 * Objednávky sú v titi_search_order (source = guide). Všetko sa viaže k hľadaniu, z ktorého
 * zákazník prišiel, a počíta sa k obdobiu toho hľadania. Sprievodca otvorený priamym
 * odkazom (bez hľadania) sa nemeria.
 */
class SprievodcaController extends Controller
{
    use ResolvesPeriod;

    /** Platba kartou nezaplatená alebo zlyhala – nie je to predaj (ako AiVyhladavanieController). */
    private const UNPAID_STATUS = 1;

    private const LIMIT = 25;

    public function index(Request $request)
    {
        [$dateFrom, $dateTo] = $this->resolvePeriod($request);
        $obdobie = ['date_from' => substr($dateFrom, 0, 10), 'date_to' => substr($dateTo, 0, 10)];

        if (! Schema::hasTable('titi_search_order') || ! Schema::hasTable('titi_search_event')) {
            return Inertia::render('Vyhladavanie/Sprievodca', ['ready' => false, 'obdobie' => $obdobie]);
        }

        return Inertia::render('Vyhladavanie/Sprievodca', [
            'ready' => true,
            'obdobie' => $obdobie,
            'funnel' => $this->funnel($dateFrom, $dateTo),
            'hladania' => $this->queries($dateFrom, $dateTo),
            'produkty' => $this->products($dateFrom, $dateTo),
        ]);
    }

    private function events(string $dateFrom, string $dateTo)
    {
        return DB::table('titi_search_event as e')
            ->join('titi_search_log as l', 'l.id', '=', 'e.search_log_id')
            ->whereBetween('l.created_at', [$dateFrom, $dateTo])
            ->where('e.source', 'guide');
    }

    /** Zaplatené objednávky produktov zo sprievodcu, mimo interných účtov. */
    private function paidOrders(string $dateFrom, string $dateTo)
    {
        return DB::table('titi_search_order as so')
            ->join('titi_search_log as l', 'l.id', '=', 'so.search_log_id')
            ->join('titi_order as o', 'o.order_id', '=', 'so.order_id')
            ->whereBetween('l.created_at', [$dateFrom, $dateTo])
            ->where('so.source', 'guide')
            ->where('o.order_status_id', '!=', self::UNPAID_STATUS)
            ->whereNotIn('o.customer_id', config('analytics.excluded_customer_ids', []));
    }

    /** Karta ukázaná → otvorený sprievodca → košík → objednávka (počty hľadaní) + tržba a zisk bez DPH. */
    private function funnel(string $dateFrom, string $dateTo): array
    {
        $events = $this->events($dateFrom, $dateTo)
            ->selectRaw('e.action, COUNT(DISTINCT e.search_log_id) as hladani, COUNT(*) as pocet')
            ->groupBy('e.action')
            ->get()
            ->keyBy('action');

        $order = $this->paidOrders($dateFrom, $dateTo)
            ->selectRaw('COUNT(DISTINCT so.search_log_id) as hladani, COUNT(DISTINCT so.order_id) as objednavok,
                SUM(so.quantity) as kusov, SUM(so.total) as trzba, SUM(so.zisk) as zisk')
            ->first();

        return [
            'zobrazene' => (int) ($events['show']->hladani ?? 0),
            'otvorene' => (int) ($events['open']->hladani ?? 0),
            'kosik' => (int) ($events['cart']->hladani ?? 0),
            'produktov_v_kosiku' => (int) ($events['cart']->pocet ?? 0),
            'objednane' => (int) ($order->hladani ?? 0),
            'objednavok' => (int) ($order->objednavok ?? 0),
            'kusov' => (int) ($order->kusov ?? 0),
            'trzba' => round((float) ($order->trzba ?? 0), 2),
            'zisk' => round((float) ($order->zisk ?? 0), 2),
        ];
    }

    /** Hľadania, pri ktorých sa karta ukázala: koľkokrát, koľkí ju otvorili, došli do košíka a aký zisk. */
    private function queries(string $dateFrom, string $dateTo): array
    {
        $zisk = $this->paidOrders($dateFrom, $dateTo)
            ->selectRaw('l.query, SUM(so.zisk) as zisk')
            ->groupBy('l.query')
            ->pluck('zisk', 'query');

        return $this->events($dateFrom, $dateTo)
            ->selectRaw("l.query,
                COUNT(DISTINCT CASE WHEN e.action = 'show' THEN e.search_log_id END) as zobrazene,
                COUNT(DISTINCT CASE WHEN e.action = 'open' THEN e.search_log_id END) as otvorene,
                COUNT(DISTINCT CASE WHEN e.action = 'cart' THEN e.search_log_id END) as kosik")
            ->groupBy('l.query')
            ->orderByDesc('zobrazene')
            ->orderByDesc('otvorene')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn ($r) => [
                'query' => $r->query,
                'zobrazene' => (int) $r->zobrazene,
                'otvorene' => (int) $r->otvorene,
                'kosik' => (int) $r->kosik,
                'zisk' => round((float) ($zisk[$r->query] ?? 0), 2),
            ])
            ->all();
    }

    /** Produkty, ktoré si zákazníci zo sprievodcu najčastejšie dávajú do košíka. */
    private function products(string $dateFrom, string $dateTo): array
    {
        $rows = $this->events($dateFrom, $dateTo)
            ->where('e.action', 'cart')
            ->selectRaw('e.product_id, COUNT(*) as pocet')
            ->groupBy('e.product_id')
            ->orderByDesc('pocet')
            ->limit(self::LIMIT)
            ->get();

        $names = DB::table('titi_product_description')
            ->whereIn('product_id', $rows->pluck('product_id')->all() ?: [0])
            ->pluck('name', 'product_id');

        return $rows->map(fn ($r) => [
            'product_id' => (int) $r->product_id,
            'name' => $names[$r->product_id] ?? ('#'.$r->product_id),
            'pocet' => (int) $r->pocet,
        ])->all();
    }
}
