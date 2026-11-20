<?php

namespace Tests\Feature;

use App\Services\SeoAudit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * SEO kontrola e-shopu: body auditu overované na živom webe (tu nahradený falošným)
 * a ukladanie výsledkov do titi_seo_check (tabuľka e-shopu – analytika nemá migrácie).
 */
class SeoKontrolaTest extends TestCase
{
    private const BASE = 'https://eshop.test';

    /** @var array<string, mixed> */
    private array $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('analytics.eshop_url', self::BASE);
        config()->set('analytics.eshop_old_domain', 'https://stara.test/');

        $this->site = [
            'http://eshop.test/' => Http::response('', 301, ['Location' => self::BASE.'/']),
            'https://www.eshop.test/' => Http::response('', 301, ['Location' => self::BASE.'/']),
            'https://stara.test/' => Http::response('', 301, ['Location' => self::BASE.'/']),
            self::BASE.'/home' => Http::response('', 301, ['Location' => self::BASE]),
            self::BASE.'/robots.txt' => Http::response("User-agent: *\nAllow: /\nDisallow: /kosik/\n\nUser-agent: AhrefsSiteAudit\nDisallow: /\n\nSitemap: ".self::BASE."/sitemap.xml\n"),
            self::BASE.'/llms.txt' => Http::response('- [Kontakt]('.self::BASE.'/kontakt): kontakt'),
            self::BASE.'/sitemap.xml' => Http::response($this->xml(['/sitemap-static.xml', '/sitemap-categories.xml', '/sitemap-products-1.xml'])),
            self::BASE.'/sitemap-static.xml' => Http::response($this->xml(['/', '/kontakt'])),
            self::BASE.'/sitemap-categories.xml' => Http::response($this->xml(['/produkty/pisanie'])),
            self::BASE.'/sitemap-products-1.xml' => Http::response($this->xml(['/produkt/detail/1/pero'])),
            self::BASE.'/' => $this->page('/', 'Titi Papiernictvo – školské potreby'),
            self::BASE.'/kontakt' => $this->page('/kontakt', 'Kontakt – Titi Papiernictvo'),
            self::BASE.'/produkty/pisanie' => $this->page('/produkty/pisanie', 'Písanie | Titi Papiernictvo', '<h1>Písanie</h1>'),
            self::BASE.'/produkt/detail/1/pero' => $this->page('/produkt/detail/1/pero', 'Pero | Titi Papiernictvo', '<h1>Pero</h1>'),
        ];
    }

    public function test_requires_login(): void
    {
        $this->get('/seo-kontrola')->assertRedirect(route('login'));
        $this->post('/seo-kontrola')->assertRedirect(route('login'));
    }

    public function test_healthy_site_passes_every_check(): void
    {
        $this->fakeSite();

        $result = app(SeoAudit::class)->run();

        $this->assertTrue($result['reachable']);
        $this->assertSame([], $this->failed($result));
        $this->assertSame(0, $result['failed']);
        $this->assertSame(16, $result['total']);
    }

    public function test_reports_what_the_audit_found(): void
    {
        $this->site[self::BASE.'/sitemap-static.xml'] = Http::response($this->xml(['/', '/kontakt', '/vernostny-program']));
        $this->site[self::BASE.'/llms.txt'] = Http::response('- [Kontakt]('.self::BASE.'/kontakt) - [Hľadanie]('.self::BASE.'/search)');
        $this->site[self::BASE.'/search'] = Http::response('', 302, ['Location' => self::BASE.'/']);
        $this->site[self::BASE.'/home'] = $this->page('/', 'Titi Papiernictvo – školské potreby');
        $this->site['https://www.eshop.test/'] = Http::failedConnection();
        $this->site[self::BASE.'/robots.txt'] = Http::response("User-agent: *\nDisallow: /\n");
        $this->site[self::BASE.'/'] = $this->page('/', 'Titi Papiernictvo – školské potreby', '<script>{&quot;clear-category-cache&quot;:{&quot;uri&quot;:&quot;x&quot;}}</script>');
        $this->site[self::BASE.'/kontakt'] = $this->page('/kontakt', 'Kontakt | Titi Papiernictvo | Titi Papiernictvo', '', '');
        $this->site[self::BASE.'/produkty/pisanie'] = $this->page('/produkty/', 'Pero | Titi Papiernictvo');
        $this->site[self::BASE.'/produkt/detail/1/pero'] = $this->page('/produkt/detail/1/pero', 'Pero | Titi Papiernictvo', '<div data-page="{&quot;nc6&quot;:0.84,&quot;dodavatel&quot;:7}"></div>');
        $this->fakeSite();

        $result = app(SeoAudit::class)->run();
        $failed = $this->failed($result);

        $this->assertEqualsCanonicalizing([
            'www', 'home', 'robots', 'sitemap-static', 'sitemap-categories', 'llms',
            'title', 'description', 'duplicates', 'internal-data', 'routes', 'h1',
        ], array_keys($failed));

        $this->assertStringContainsString('bez odpovede', $failed['www'][0]);
        $this->assertStringContainsString('200', $failed['home'][0]);
        $this->assertCount(2, $failed['robots']);
        $this->assertSame([self::BASE.'/vernostny-program → 404'], $failed['sitemap-static']);
        $this->assertStringContainsString('canonical ukazuje inam', $failed['sitemap-categories'][0]);
        $this->assertSame([self::BASE.'/search → 302 (presmeruje na '.self::BASE.'/)'], $failed['llms']);
        $this->assertStringContainsString('značka je v titulku viackrát', $failed['title'][0]);
        $this->assertSame([self::BASE.'/kontakt → chýba meta popis'], $failed['description']);
        $this->assertStringContainsString('/produkty/pisanie, /produkt/detail/1/pero', $failed['duplicates'][0]);
        $this->assertStringContainsString('nc6, dodavatel', $failed['internal-data'][0]);
        $this->assertStringContainsString('clear-category-cache', $failed['routes'][0]);
        $this->assertCount(2, $failed['h1']);
    }

    public function test_unreachable_site_is_not_reported_as_broken_seo(): void
    {
        Http::fake(fn () => Http::failedConnection());

        $result = app(SeoAudit::class)->run();

        $this->assertFalse($result['reachable']);
        $this->assertSame([], $result['checks']);
    }

    public function test_run_is_stored_and_page_shows_changes_since_last_run(): void
    {
        $this->createTable();
        $this->fakeSite();

        $this->withSession(['analytics_authed' => true])->post('/seo-kontrola')->assertRedirect(route('seo-kontrola'));

        $this->site[self::BASE.'/kontakt'] = Http::response('', 404);
        Cache::forget('seo_check.cooldown');
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeSite();

        $this->withSession(['analytics_authed' => true])->post('/seo-kontrola');

        $this->assertSame(2, DB::table('titi_seo_check')->count());
        $this->assertSame([0, 2], DB::table('titi_seo_check')->orderBy('id')->pluck('failed')->all());

        $this->withSession(['analytics_authed' => true])
            ->get('/seo-kontrola')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('SeoKontrola/Index')
                ->where('stored', true)
                ->where('last.failed', 2)
                ->where('last.total', 16)
                ->has('historia', 2)
                ->has('zmeny', 2)
                ->where('zmeny.0.ok', false)
            );
    }

    public function test_second_run_within_a_minute_does_not_hit_the_eshop_again(): void
    {
        $this->createTable();
        $this->fakeSite();

        $this->withSession(['analytics_authed' => true])->post('/seo-kontrola');
        $this->withSession(['analytics_authed' => true])->post('/seo-kontrola')->assertRedirect(route('seo-kontrola'));

        $this->assertSame(1, DB::table('titi_seo_check')->count());
    }

    public function test_works_before_the_table_exists(): void
    {
        $this->fakeSite();

        $this->withSession(['analytics_authed' => true])
            ->get('/seo-kontrola')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('stored', false)->where('last', null));

        $this->withSession(['analytics_authed' => true])->post('/seo-kontrola');

        $this->withSession(['analytics_authed' => true])
            ->get('/seo-kontrola')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('stored', false)
                ->where('last.failed', 0)
                ->has('historia', 1)
            );
    }

    private function fakeSite(): void
    {
        Http::fake(fn (Request $request) => $this->site[$request->url()] ?? Http::response('', 404));
    }

    /**
     * @return array<string, list<string>>
     */
    private function failed(array $result): array
    {
        return collect($result['checks'])->reject(fn (array $check): bool => $check['ok'])->pluck('problems', 'key')->all();
    }

    private function createTable(): void
    {
        Schema::create('titi_seo_check', function (Blueprint $t) {
            $t->id();
            $t->dateTime('created_at');
            $t->unsignedSmallInteger('total');
            $t->unsignedSmallInteger('failed');
            $t->longText('results');
        });
    }

    /**
     * @param  list<string>  $paths
     */
    private function xml(array $paths): string
    {
        return '<urlset>'.implode('', array_map(fn (string $path): string => '<url><loc>'.self::BASE.$path.'</loc></url>', $paths)).'</urlset>';
    }

    private function page(string $canonicalPath, string $title, string $body = '', string $description = 'Popis stránky'): mixed
    {
        return Http::response(
            '<html><head><title inertia>'.$title.'</title>'
            .'<meta name="description" inertia content="'.$description.'">'
            .'<link rel="canonical" inertia href="'.self::BASE.$canonicalPath.'"></head><body>'.$body.'</body></html>'
        );
    }
}
