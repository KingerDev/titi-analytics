<?php

namespace App\Services;

use App\Http\Controllers\LlmVisitsController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Čo AI z e-shopu číta (llm_visits, kind = bot): prečo robot prišiel, čo otvoril kvôli otázke
 * človeka, kde dostal chybu a ktoré kategórie zo sitemapy za obdobie nevidel.
 */
class AiCrawlers
{
    /** AI otvorila stránku práve preto, že sa jej niekto pýtal. */
    private const LIVE = ['chatgpt-user', 'claude-user', 'perplexity-user', 'mistralai', 'duckassistbot'];

    /** Zbiera stránky do vyhľadávača, z ktorého AI cituje. Ostatné zbierajú texty na učenie modelov. */
    private const SEARCH = ['oai-searchbot', 'claude-searchbot', 'perplexitybot', 'youbot'];

    private const LIMIT = 25;

    private const SITEMAP_HOURS = 12;

    /** @return array<string, mixed> */
    public function report(string $from, string $to): array
    {
        $base = fn () => DB::table('llm_visits')->where('kind', 'bot')->whereBetween('created_at', [$from, $to]);
        $hasStatus = Schema::hasColumn('llm_visits', 'status');
        $paths = $base()->distinct()->pluck('path')->map(fn (string $path) => $this->normalize($path))->unique();

        return [
            'roboty' => $base()
                ->selectRaw('source, COUNT(*) as navstev, COUNT(DISTINCT path) as stranok, MAX(created_at) as naposledy'
                    .($hasStatus ? ', SUM(CASE WHEN status >= 400 THEN 1 ELSE 0 END) as chyb' : ''))
                ->groupBy('source')->orderByDesc('navstev')->get()
                ->map(fn ($row) => [
                    'source' => $row->source,
                    'label' => LlmVisitsController::SOURCE_LABELS[$row->source] ?? $row->source,
                    'ucel' => $this->purpose($row->source),
                    'navstev' => (int) $row->navstev,
                    'stranok' => (int) $row->stranok,
                    'chyb' => $hasStatus ? (int) $row->chyb : null,
                    'naposledy' => $row->naposledy,
                ])->all(),
            'otazky' => $this->pages($base()->whereIn('source', self::LIVE)),
            'chyby' => $hasStatus ? $this->pages(DB::table('llm_visits')->whereBetween('created_at', [$from, $to])->where('status', '>=', 400)) : null,
            'pokrytie' => $this->coverage($paths),
        ];
    }

    private function purpose(string $source): string
    {
        return match (true) {
            in_array($source, self::LIVE, true) => 'otazka',
            in_array($source, self::SEARCH, true) => 'vyhladavanie',
            default => 'ucenie',
        };
    }

    /** @return list<array{path: string, navstev: int, roboty: list<string>}> */
    private function pages($query): array
    {
        return $query->selectRaw('path, source, COUNT(*) as navstev')->groupBy('path', 'source')->get()
            ->groupBy(fn ($row) => $this->normalize($row->path))
            ->map(fn (Collection $rows, string $path) => [
                'path' => $path,
                'navstev' => (int) $rows->sum('navstev'),
                'roboty' => $rows->pluck('source')->unique()->map(fn ($source) => LlmVisitsController::SOURCE_LABELS[$source] ?? $source)->values()->all(),
            ])
            ->sortByDesc('navstev')->take(self::LIMIT)->values()->all();
    }

    /** @return array<string, mixed> */
    private function coverage(Collection $paths): array
    {
        $categories = $this->sitemapCategories();
        $unread = $categories?->diff($paths)->values();

        return [
            'produktov' => $paths->map(fn (string $path) => preg_match('#^/produkt/detail/(\d+)#', $path, $m) === 1 ? $m[1] : null)
                ->filter()->unique()->count(),
            'produktov_v_eshope' => DB::table('titi_product')
                ->where('status', 1)->where('titi_eshop', 1)->where('mopcena', '>', 0)->where('quantity', '>', 1)->count(),
            'kategorii' => $categories?->count(),
            'neprecitane' => $unread?->take(50)->all(),
            'neprecitanych' => $unread?->count(),
        ];
    }

    /** Cesty kategórií zo sitemapy e-shopu; null, keď sa nepodarila načítať (neukladá sa). */
    private function sitemapCategories(): ?Collection
    {
        $cached = Cache::get('ai-crawlers-categories');

        if ($cached === null) {
            try {
                $xml = Http::timeout(8)->get(rtrim((string) config('analytics.eshop_url'), '/').'/sitemap-categories.xml')->throw()->body();
            } catch (\Throwable) {
                return null;
            }

            preg_match_all('#<loc>([^<]+)</loc>#', $xml, $matches);
            $cached = array_map(
                fn (string $url) => $this->normalize((string) parse_url(html_entity_decode($url, ENT_XML1), PHP_URL_PATH)),
                $matches[1]
            );

            if ($cached === []) {
                return null;
            }

            Cache::put('ai-crawlers-categories', $cached, now()->addHours(self::SITEMAP_HOURS));
        }

        return collect($cached);
    }

    private function normalize(string $path): string
    {
        return '/'.trim(rawurldecode($path), '/');
    }
}
