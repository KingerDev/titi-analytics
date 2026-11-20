<?php

namespace App\Http\Controllers;

use App\Services\SeoAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SEO kontrola e-shopu: body SEO/GEO auditu, ktoré sa dajú overiť strojovo.
 *
 * Kontrola sa spúšťa len tlačidlom (žiadny cron) a jej výsledky sa ukladajú do
 * titi_seo_check v databáze e-shopu. Kým tabuľka neexistuje, drží sa len posledný
 * výsledok v cache, aby stránka fungovala aj pred spustením SQL.
 */
class SeoKontrolaController extends Controller
{
    private const TABLE = 'titi_seo_check';

    private const CACHE_KEY = 'seo_check.last';

    /** Najkratší odstup medzi dvoma kontrolami – každá pošle na e-shop desiatky dopytov. */
    private const COOLDOWN_SECONDS = 60;

    private const HISTORY = 10;

    public function index(): Response
    {
        $stored = Schema::hasTable(self::TABLE);
        $runs = $stored
            ? DB::table(self::TABLE)->orderByDesc('id')->limit(self::HISTORY)->get()
                ->map(fn (object $row): array => ['created_at' => $row->created_at, ...json_decode($row->results, true)])
                ->all()
            : array_filter([Cache::get(self::CACHE_KEY)]);

        $last = $runs[0] ?? null;
        $previous = $runs[1] ?? null;

        return Inertia::render('SeoKontrola/Index', [
            'stored' => $stored,
            'eshop' => rtrim((string) config('analytics.eshop_url'), '/'),
            'last' => $last,
            'zmeny' => $last && $previous ? $this->changes($last, $previous) : [],
            'historia' => array_map(fn (array $run): array => [
                'created_at' => $run['created_at'],
                'reachable' => $run['reachable'],
                'total' => $run['total'],
                'failed' => $run['failed'],
                'checked_urls' => $run['checked_urls'],
            ], $runs),
        ]);
    }

    public function run(SeoAudit $audit): RedirectResponse
    {
        if (! Cache::add('seo_check.cooldown', true, self::COOLDOWN_SECONDS)) {
            return redirect()->route('seo-kontrola');
        }

        set_time_limit(180);

        $result = $audit->run();
        $now = now()->toDateTimeString();

        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->insert([
                'created_at' => $now,
                'total' => $result['total'],
                'failed' => $result['failed'],
                'results' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } else {
            Cache::forever(self::CACHE_KEY, ['created_at' => $now, ...$result]);
        }

        return redirect()->route('seo-kontrola');
    }

    /**
     * Body, ktoré sa oproti predošlej kontrole pokazili alebo opravili.
     *
     * @return list<array{label: string, ok: bool}>
     */
    private function changes(array $last, array $previous): array
    {
        $before = collect($previous['checks'])->pluck('ok', 'key');

        return collect($last['checks'])
            ->filter(fn (array $check): bool => $before->has($check['key']) && $before[$check['key']] !== $check['ok'])
            ->map(fn (array $check): array => ['label' => $check['label'], 'ok' => $check['ok']])
            ->values()
            ->all();
    }
}
