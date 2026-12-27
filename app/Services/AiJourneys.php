<?php

namespace App\Services;

use App\Http\Controllers\LlmVisitsController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Kto prišiel z AI a kadiaľ po webe prešiel: stránky, hľadania, košík a ako to skončilo.
 *
 * E-shop (VisitAttributionService) zapisuje do titi_visit_page každú stránku návštevy z AI.
 * Návštevy spred tejto tabuľky majú aspoň prvú stránku z titi_visit. Časy sú v UTC.
 */
class AiJourneys
{
    private const UNPAID_STATUS = 1;

    private const VISIT_LIMIT = 100;

    private const TOP_LIMIT = 25;

    /** Stránky, ktorým z adresy nevznikne zrozumiteľný názov. */
    private const PAGE_NAMES = [
        '/' => 'Úvodná stránka',
        '/search' => 'Hľadanie',
        '/pokladna' => 'Pokladňa',
        '/checkout' => 'Dokončenie objednávky',
        '/titi-predajne' => 'Predajne',
        '/vernostny-program' => 'Vernostný program',
        '/titi-app' => 'Aplikácia Titi',
        '/ai-vysledky' => 'Výsledky z AI chatu',
        '/o-nas' => 'O nás',
        '/obchodne-podmienky' => 'Obchodné podmienky',
        '/login' => 'Prihlásenie',
        '/register' => 'Registrácia',
    ];

    /** @var Collection<int|string, string> */
    private Collection $productNames;

    /** @var Collection<string, string> */
    private Collection $categoryNames;

    /** @return array{navstevy: list<array<string, mixed>>, stranky: list<array<string, mixed>>, hladania: list<array<string, mixed>>} */
    public function report(string $from, string $to): array
    {
        $visits = $this->aiVisits($from, $to)->orderByDesc('v.created_at')->limit(self::VISIT_LIMIT)
            ->get(['v.visit_key', 'v.source', 'v.device', 'v.landing_path', 'v.landing_status', 'v.created_at']);
        $keys = $visits->pluck('visit_key');

        $hasPages = Schema::hasTable('titi_visit_page');
        $pages = $hasPages
            ? DB::table('titi_visit_page')->whereIn('visit_key', $keys)->orderBy('page_no')->get()->groupBy('visit_key')
            : collect();
        $events = DB::table('titi_visit_event')->whereIn('visit_key', $keys)->whereIn('action', ['cart', 'checkout'])
            ->orderBy('created_at')->get()->groupBy('visit_key');
        $orders = DB::table('titi_visit_order as vo')->join('titi_order as o', 'o.order_id', '=', 'vo.order_id')
            ->whereIn('vo.ai_visit_key', $keys)
            ->whereNotIn('o.customer_id', config('analytics.excluded_customer_ids', [])) // ako v AiSales
            ->orderBy('o.order_id')
            ->get(['vo.ai_visit_key', 'o.order_id', 'o.order_status_id'])->groupBy('ai_visit_key');
        $top = $hasPages ? $this->viewedPages($from, $to) : collect();

        $this->loadNames($pages->flatten(1)->concat($top)->pluck('path')->concat($visits->pluck('landing_path')), $events->flatten(1));

        return [
            'navstevy' => $visits->map(fn ($visit) => $this->journey(
                $visit,
                $pages->get($visit->visit_key, collect()),
                $events->get($visit->visit_key, collect()),
                $orders->get($visit->visit_key, collect()),
            ))->all(),
            'stranky' => $this->topPages($top),
            'hladania' => $this->topSearches($top),
        ];
    }

    private function aiVisits(string $from, string $to): \Illuminate\Database\Query\Builder
    {
        return DB::table('titi_visit as v')->where('v.channel', 'ai')->whereBetween('v.created_at', [$from, $to]);
    }

    /** @return array<string, mixed> */
    private function journey(object $visit, Collection $pages, Collection $events, Collection $orders): array
    {
        if ($pages->isEmpty()) {
            $pages = collect([(object) [
                'path' => $visit->landing_path, 'keyword' => null, 'status' => $visit->landing_status, 'created_at' => $visit->created_at,
            ]]);
        }

        return [
            'key' => $visit->visit_key,
            'cas' => $visit->created_at,
            'nastroj' => LlmVisitsController::SOURCE_LABELS[$visit->source] ?? $visit->source,
            'zariadenie' => $visit->device,
            'kroky' => $this->steps($pages, $events->where('action', 'cart')),
            ...$this->result($events, $orders),
        ];
    }

    /**
     * Stránky v poradí, ako ich človek otváral, a medzi nimi pridania do košíka.
     *
     * @return list<array{typ: string, nazov: string, path: string|null, sekund: int|null, chyba: bool}>
     */
    private function steps(Collection $pages, Collection $carts): array
    {
        // Obnovenie stránky nie je nový krok.
        $pages = $pages->values();
        $views = $pages->reject(fn ($page, int $i) => $i > 0
            && [$page->path, $page->keyword] === [$pages[$i - 1]->path, $pages[$i - 1]->keyword])->values();

        $steps = $views->map(function ($page, int $i) use ($views) {
            $next = $views->get($i + 1);

            return [
                ...$this->describe($page->path, $page->keyword),
                'sekund' => $next ? max(0, strtotime($next->created_at) - strtotime($page->created_at)) : null,
                'chyba' => (int) $page->status >= 400,
                'cas' => $page->created_at,
            ];
        })->concat($carts->map(fn ($cart) => [
            'typ' => 'kosik',
            'nazov' => $this->productNames[$cart->product_id] ?? '#'.$cart->product_id,
            'path' => null,
            'sekund' => null,
            'chyba' => false,
            'cas' => $cart->created_at,
        ]));

        // Triedenie je stabilné: pri rovnakom čase ide stránka pred košíkom.
        return $steps->sortBy('cas')->map(fn (array $step) => collect($step)->except('cas')->all())->values()->all();
    }

    /** @return array{vysledok: string, objednavka: int|null} */
    private function result(Collection $events, Collection $orders): array
    {
        $paid = $orders->firstWhere('order_status_id', '!=', self::UNPAID_STATUS);
        $order = $paid ?? $orders->first();

        return [
            'vysledok' => match (true) {
                $paid !== null => 'objednavka',
                $order !== null => 'nezaplatena',
                $events->contains('action', 'checkout') => 'pokladna',
                $events->contains('action', 'cart') => 'kosik',
                default => 'nic',
            },
            'objednavka' => $order ? (int) $order->order_id : null,
        ];
    }

    private function viewedPages(string $from, string $to): Collection
    {
        return $this->aiVisits($from, $to)->join('titi_visit_page as p', 'p.visit_key', '=', 'v.visit_key')
            ->selectRaw('p.path, p.keyword, COUNT(DISTINCT p.visit_key) as navstev')
            ->groupBy('p.path', 'p.keyword')->orderByDesc('navstev')->get();
    }

    /** Kategórie a ostatné stránky; produkty a hľadania majú vlastné tabuľky. */
    private function topPages(Collection $pages): array
    {
        return $pages->map(fn ($page) => [...$this->describe($page->path, $page->keyword), 'navstev' => (int) $page->navstev])
            ->whereIn('typ', ['kategoria', 'stranka'])->take(self::TOP_LIMIT)->values()->all();
    }

    private function topSearches(Collection $pages): array
    {
        return $pages->whereNotNull('keyword')->groupBy(fn ($page) => mb_strtolower($page->keyword))
            ->map(fn (Collection $rows, string|int $keyword) => ['hladane' => (string) $keyword, 'navstev' => (int) $rows->sum('navstev')])
            ->sortByDesc('navstev')->take(self::TOP_LIMIT)->values()->all();
    }

    /** @return array{typ: string, nazov: string, path: string} */
    private function describe(string $path, ?string $keyword): array
    {
        $path = rawurldecode($path);
        $slug = Str::afterLast(rtrim($path, '/'), '/');

        if ($path === '/search' && $keyword !== null) {
            return ['typ' => 'hladanie', 'nazov' => $keyword, 'path' => $path];
        }

        if ($productId = $this->productId($path)) {
            return ['typ' => 'produkt', 'nazov' => $this->productNames[$productId] ?? $this->readable($slug), 'path' => $path];
        }

        if (str_starts_with($path, '/produkty/')) {
            return ['typ' => 'kategoria', 'nazov' => $this->categoryNames[$this->slugKey($slug)] ?? $this->readable($slug), 'path' => $path];
        }

        $prefix = match (true) {
            str_starts_with($path, '/titi-predajne/') => 'Predajňa ',
            str_starts_with($path, '/blog/') => 'Blog: ',
            default => '',
        };

        return ['typ' => 'stranka', 'nazov' => self::PAGE_NAMES[$path] ?? $prefix.$this->readable($slug), 'path' => $path];
    }

    private function loadNames(Collection $paths, Collection $events): void
    {
        $productIds = $paths->map(fn (string $path) => $this->productId($path))->concat($events->pluck('product_id'))->filter()->unique()->values();

        $this->productNames = DB::table('titi_product_description')->whereIn('product_id', $productIds)->pluck('name', 'product_id');
        $this->categoryNames = $paths->contains(fn (string $path) => str_starts_with($path, '/produkty/'))
            ? DB::table('titi_category_description')->pluck('name')
                ->mapWithKeys(fn (string $name) => [$this->slugKey($name) => $this->withoutShouting($name)])
            : collect();
    }

    private function productId(string $path): ?int
    {
        return preg_match('#^/produkt/detail/(\d+)#', $path, $match) === 1 ? (int) $match[1] : null;
    }

    /** Názov kategórie aj jej adresa vyjdú rovnako, nech sa v slugu menia pomlčky a čiarky akokoľvek. */
    private function slugKey(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($text)));
    }

    /** Hlavné kategórie sú v databáze veľkými písmenami. */
    private function withoutShouting(string $name): string
    {
        return $name === mb_strtoupper($name) ? Str::ucfirst(Str::lower($name)) : $name;
    }

    private function readable(string $slug): string
    {
        return Str::ucfirst(str_replace('-', ' ', $slug));
    }
}
