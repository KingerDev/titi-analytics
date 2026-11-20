<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Strojovo overiteľné body SEO/GEO auditu e-shopu, kontrolované na živom webe.
 *
 * Produkcia zle znáša stovky dopytov naraz (výpadok pri prechádzaní Ahrefs), preto sa
 * z kategórií a produktov berie len vzorka a naraz idú najviac štyri dopyty.
 */
class SeoAudit
{
    private const CONCURRENCY = 4;

    private const BRAND = 'Titi Papiernictvo';

    private const MAX_PROBLEMS = 25;

    /** Stĺpce, ktoré e-shop nesmie poslať do prehliadača (nákupné ceny, zisk, dodávateľ). */
    private const INTERNAL_KEYS = ['"nc6"', '"nakup_bdph"', '"zisk_bdph"', '"prirazka_bdph"', '"price_sevt"', '"dodavatel"'];

    /** Servisné a ladiace adresy, ktoré nemajú byť v zozname ciest v zdrojovom kóde stránky. */
    private const INTERNAL_ROUTES = '#"(clear-[a-z-]*cache|telescope[^"]*|pulse[^"]*|horizon[^"]*)"\s*:#';

    private string $base;

    private string $host;

    /** @var array<string, Response|null> */
    private array $responses = [];

    /**
     * @return array{reachable: bool, base: string, checked_urls: int, duration_ms: int, total: int, failed: int, checks: list<array{key: string, group: string, label: string, ok: bool, summary: string, problems: list<string>}>}
     */
    public function run(): array
    {
        $started = microtime(true);
        $this->responses = [];
        $this->base = rtrim((string) config('analytics.eshop_url'), '/');
        $this->host = (string) parse_url($this->base, PHP_URL_HOST);
        $scheme = (string) parse_url($this->base, PHP_URL_SCHEME);

        $sitemap = $this->base.'/sitemap.xml';
        $robots = $this->base.'/robots.txt';
        $llms = $this->base.'/llms.txt';
        $home = $this->base.'/home';
        $http = 'http://'.$this->host.'/';
        $www = $scheme.'://www.'.$this->host.'/';
        $oldDomain = (string) config('analytics.eshop_old_domain');

        $this->fetch(array_filter([$sitemap, $robots, $llms, $home, $http, $www, $oldDomain]));

        if ($this->responses[$sitemap] === null && $this->responses[$robots] === null) {
            return $this->result(false, [], $started);
        }

        $maps = $this->locations($this->body($sitemap));
        $this->fetch($maps);

        $static = $categories = $products = [];
        foreach ($maps as $map) {
            $urls = $this->locations($this->body($map));
            if (str_contains($map, 'sitemap-products')) {
                $products = [...$products, ...$urls];
            } elseif (str_contains($map, 'sitemap-categories')) {
                $categories = $urls;
            } else {
                $static = [...$static, ...$urls];
            }
        }

        $sample = (int) config('analytics.seo_sample', 10);
        $categories = collect($categories)->shuffle()->take($sample)->values()->all();
        $products = collect($products)->shuffle()->take($sample)->values()->all();
        $llmsLinks = $this->llmsLinks($this->body($llms));

        $this->fetch([...$static, ...$categories, ...$products, ...$llmsLinks]);
        $pages = array_values(array_unique([...$static, ...$categories, ...$products]));

        $checks = [
            $this->redirectCheck('https', 'Adresa cez http presmeruje na https', $http, $this->base.'/'),
            $this->redirectCheck('www', 'Adresa s www presmeruje na verziu bez www', $www, $this->base.'/'),
            $this->redirectCheck('home', '/home presmeruje na úvodnú stránku', $home, $this->base.'/'),
            ...($oldDomain !== '' ? [$this->redirectCheck('old-domain', 'Stará doména presmeruje na e-shop', $oldDomain, $this->base.'/')] : []),
            $this->robotsCheck($robots),
            $this->check('sitemap-maps', 'Sitemap', 'Sitemap a všetky jej časti sa načítajú', $this->statusProblems([$sitemap, ...$maps]), count($maps) + 1),
            $this->check('sitemap-static', 'Sitemap', 'Statické stránky a predajne zo sitemapy', $this->pageProblems($static), count($static)),
            $this->check('sitemap-categories', 'Sitemap', 'Kategórie zo sitemapy (náhodná vzorka)', $this->pageProblems($categories), count($categories)),
            $this->check('sitemap-products', 'Sitemap', 'Produkty zo sitemapy (náhodná vzorka)', $this->pageProblems($products), count($products)),
            $this->check('llms', 'llms.txt', 'Odkazy v llms.txt vedú na existujúce stránky', [...$this->statusProblems([$llms]), ...$this->pageProblems($llmsLinks)], count($llmsLinks)),
            $this->check('title', 'Titulky a popisy', 'Každá stránka má titulok a značka je v ňom najviac raz', $this->titleProblems($pages), count($pages)),
            $this->check('description', 'Titulky a popisy', 'Každá stránka má meta popis', $this->descriptionProblems($pages), count($pages)),
            $this->check('duplicates', 'Titulky a popisy', 'Titulky sa medzi stránkami neopakujú', $this->duplicateTitleProblems($pages), count($pages)),
            $this->check('internal-data', 'Zdrojový kód', 'V kóde produktu nie sú nákupné ceny, zisk ani dodávateľ', $this->internalDataProblems($products), count($products)),
            $this->check('routes', 'Zdrojový kód', 'Zoznam ciest v kóde stránky neobsahuje servisné adresy', $this->internalRouteProblems($this->base.'/'), 1),
            $this->check('h1', 'Zdrojový kód', 'Nadpis H1 je v HTML aj bez JavaScriptu (Fáza 2 – vykresľovanie na serveri)', $this->headingProblems([...$categories, ...$products]), count($categories) + count($products)),
        ];

        return $this->result(true, $checks, $started);
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     */
    private function result(bool $reachable, array $checks, float $started): array
    {
        return [
            'reachable' => $reachable,
            'base' => $this->base,
            'checked_urls' => count($this->responses),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'total' => count($checks),
            'failed' => count(array_filter($checks, fn (array $check): bool => ! $check['ok'])),
            'checks' => $checks,
        ];
    }

    /**
     * @param  list<string>  $problems
     */
    private function check(string $key, string $group, string $label, array $problems, int $count): array
    {
        return [
            'key' => $key,
            'group' => $group,
            'label' => $label,
            'ok' => $problems === [],
            'summary' => $problems === []
                ? "V poriadku, overených adries: {$count}"
                : 'Nájdené problémy: '.count($problems)." (overených adries: {$count})",
            'problems' => array_slice($problems, 0, self::MAX_PROBLEMS),
        ];
    }

    private function redirectCheck(string $key, string $label, string $from, string $target): array
    {
        $response = $this->responses[$from] ?? null;
        $location = (string) $response?->header('Location');

        $problems = match (true) {
            $response === null => ["{$from} → bez odpovede (certifikát, DNS alebo nedostupný server)"],
            ! in_array($response->status(), [301, 308], true) => ["{$from} → {$response->status()}, čaká sa trvalé presmerovanie 301"],
            rtrim($this->absolute($location, $from), '/') !== rtrim($target, '/') => ["{$from} → presmeruje na {$location}, čaká sa {$target}"],
            default => [],
        };

        return $this->check($key, 'Presmerovania', $label, $problems, 1);
    }

    private function robotsCheck(string $url): array
    {
        $problems = $this->statusProblems([$url]);

        if ($problems === []) {
            $body = $this->body($url);

            if (! preg_match('#^Sitemap:\s*'.preg_quote($this->base.'/sitemap.xml', '#').'\s*$#mi', $body)) {
                $problems[] = 'Chýba riadok Sitemap: '.$this->base.'/sitemap.xml';
            }

            if (preg_match('#^User-agent:\s*\*\s*$(?:\R(?!User-agent:).*)*?\RDisallow:\s*/\s*$#mi', $body)) {
                $problems[] = 'Celý web je zakázaný pre všetky vyhľadávače (Disallow: /)';
            }
        }

        return $this->check('robots', 'robots.txt', 'robots.txt je dostupný, odkazuje na sitemap a nezakazuje celý web', $problems, 1);
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function statusProblems(array $urls): array
    {
        $problems = [];

        foreach ($urls as $url) {
            $response = $this->responses[$url] ?? null;

            if ($response === null || $response->status() !== 200) {
                $problems[] = $url.' → '.$this->describe($response);
            }
        }

        return $problems;
    }

    /**
     * Stránka musí vrátiť 200 bez presmerovania a jej canonical musí byť tá istá adresa.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function pageProblems(array $urls): array
    {
        $problems = $this->statusProblems($urls);

        foreach ($urls as $url) {
            $canonical = $this->tag($url, '#<link rel="canonical"[^>]*href="([^"]+)"#');

            if ($canonical !== null && $this->path($canonical) !== $this->path($url)) {
                $problems[] = "{$url} → canonical ukazuje inam ({$canonical})";
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function titleProblems(array $urls): array
    {
        $problems = [];

        foreach ($this->loaded($urls) as $url) {
            $title = trim((string) $this->tag($url, '#<title[^>]*>([^<]*)</title>#'));

            if ($title === '') {
                $problems[] = "{$url} → chýba titulok";
            } elseif (substr_count($title, self::BRAND) > 1) {
                $problems[] = "{$url} → značka je v titulku viackrát („{$title}“)";
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function descriptionProblems(array $urls): array
    {
        $problems = [];

        foreach ($this->loaded($urls) as $url) {
            if (trim((string) $this->tag($url, '#<meta name="description"[^>]*content="([^"]*)"#')) === '') {
                $problems[] = "{$url} → chýba meta popis";
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function duplicateTitleProblems(array $urls): array
    {
        $byTitle = [];

        foreach ($this->loaded($urls) as $url) {
            $title = trim((string) $this->tag($url, '#<title[^>]*>([^<]*)</title>#'));

            if ($title !== '') {
                $byTitle[$title][] = $this->path($url);
            }
        }

        $problems = [];
        foreach ($byTitle as $title => $paths) {
            if (count($paths) > 1) {
                $problems[] = "„{$title}“ majú: ".implode(', ', $paths);
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function internalDataProblems(array $urls): array
    {
        $problems = [];

        foreach ($this->loaded($urls) as $url) {
            $body = html_entity_decode($this->body($url));
            $found = array_filter(self::INTERNAL_KEYS, fn (string $key): bool => str_contains($body, $key));

            if ($found !== []) {
                $problems[] = "{$url} → v kóde je ".implode(', ', array_map(fn (string $key): string => trim($key, '"'), $found));
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function internalRouteProblems(string $url): array
    {
        if (! array_key_exists($url, $this->responses)) {
            $this->fetch([$url]);
        }

        preg_match_all(self::INTERNAL_ROUTES, html_entity_decode($this->body($url)), $matches);
        $names = array_values(array_unique($matches[1]));

        return $names === [] ? [] : ["{$url} → v kóde sú cesty: ".implode(', ', array_slice($names, 0, 8))];
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function headingProblems(array $urls): array
    {
        $problems = [];

        foreach ($this->loaded($urls) as $url) {
            if (! preg_match('#<h1[\s>]#i', $this->body($url))) {
                $problems[] = "{$url} → v HTML zo servera nie je H1";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function llmsLinks(string $body): array
    {
        preg_match_all('#\((https?://[^)\s]+)\)#', $body, $matches);

        return collect($matches[1])
            ->filter(fn (string $url): bool => str_starts_with($url, $this->base))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function locations(string $xml): array
    {
        preg_match_all('#<loc>([^<]+)</loc>#', $xml, $matches);

        return array_map(fn (string $url): string => html_entity_decode($url, ENT_XML1), $matches[1]);
    }

    /**
     * Adresy, ktoré vrátili stránku – chýbajúce už hlási kontrola sitemapy.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function loaded(array $urls): array
    {
        return array_values(array_filter($urls, fn (string $url): bool => ($this->responses[$url] ?? null)?->status() === 200));
    }

    private function tag(string $url, string $pattern): ?string
    {
        return preg_match($pattern, $this->body($url), $match) ? html_entity_decode($match[1]) : null;
    }

    private function body(string $url): string
    {
        return (string) ($this->responses[$url] ?? null)?->body();
    }

    private function describe(?Response $response): string
    {
        if ($response === null) {
            return 'bez odpovede';
        }

        $location = $response->header('Location');

        return $response->status().($location ? " (presmeruje na {$location})" : '');
    }

    private function absolute(string $location, string $from): string
    {
        return str_starts_with($location, '/')
            ? parse_url($from, PHP_URL_SCHEME).'://'.parse_url($from, PHP_URL_HOST).$location
            : $location;
    }

    private function path(string $url): string
    {
        return rawurldecode((string) parse_url($url, PHP_URL_PATH)) ?: '/';
    }

    /**
     * @param  array<int, string>  $urls
     */
    private function fetch(array $urls): void
    {
        $urls = array_values(array_unique(array_filter($urls, fn (string $url): bool => ! array_key_exists($url, $this->responses))));

        foreach (array_chunk($urls, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (string $url) => $pool->as($url)
                    ->withUserAgent('Mozilla/5.0 (compatible; TitiSeoCheck/1.0)')
                    ->withoutRedirecting()
                    ->timeout(20)
                    ->get($url),
                $chunk
            ));

            foreach ($chunk as $url) {
                $this->responses[$url] = ($responses[$url] ?? null) instanceof Response ? $responses[$url] : null;
            }
        }
    }
}
