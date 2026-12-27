<?php

namespace Tests\Feature;

use App\Services\AiSales;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Stránka AI predaj: podiel AI na tržbách webu, objednávky s AI, porovnanie zdrojov a AI roboty.
 * Tabuľky e-shopu test vytvára v sqlite (analytika nemá migrácie).
 */
class AiPredajTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('analytics.excluded_customer_ids', [2]);
        config()->set('analytics.eshop_url', 'https://eshop.test');
        config()->set('inertia.ssr.enabled', false); // aj SSR ide cez Http

        Http::preventStrayRequests();
        Http::fake(['eshop.test/sitemap-categories.xml' => Http::response(
            '<urlset><url><loc>https://eshop.test/produkty/pisanie</loc></url><url><loc>https://eshop.test/produkty/skolske-tasky,-batohy</loc></url></urlset>'
        )]);

        Schema::create('titi_visit', function (Blueprint $t) {
            $t->char('visit_key', 26)->primary();
            $t->string('visitor_id');
            $t->string('channel');
            $t->string('source');
            $t->string('landing_path');
            $t->unsignedSmallInteger('landing_status')->nullable();
            $t->string('device')->default('mobile');
            $t->unsignedSmallInteger('pages')->default(1);
            $t->dateTime('created_at');
        });
        Schema::create('titi_visit_event', function (Blueprint $t) {
            $t->char('visit_key', 26);
            $t->string('action');
            $t->unsignedInteger('product_id')->default(0);
            $t->dateTime('created_at');
        });
        Schema::create('titi_visit_order', function (Blueprint $t) {
            $t->unsignedInteger('order_id')->primary();
            $t->char('visit_key', 26);
            $t->char('ai_visit_key', 26)->nullable();
            $t->dateTime('created_at');
        });
        Schema::create('titi_visit_page', function (Blueprint $t) {
            $t->char('visit_key', 26);
            $t->unsignedSmallInteger('page_no');
            $t->string('path');
            $t->string('keyword')->nullable();
            $t->unsignedSmallInteger('status')->nullable();
            $t->dateTime('created_at');
        });
        Schema::create('titi_category_description', function (Blueprint $t) {
            $t->unsignedInteger('category_id')->primary();
            $t->string('name');
        });
        Schema::create('titi_order', function (Blueprint $t) {
            $t->unsignedInteger('order_id')->primary();
            $t->unsignedInteger('customer_id')->default(0);
            $t->string('email');
            $t->unsignedInteger('order_status_id')->default(4);
            $t->boolean('is_app_order')->default(0);
            $t->dateTime('date_added');
        });
        Schema::create('titi_order_product', function (Blueprint $t) {
            $t->id('order_product_id');
            $t->unsignedInteger('order_id');
            $t->unsignedInteger('product_id');
            $t->string('name');
            $t->unsignedInteger('quantity');
            $t->decimal('total', 12, 4);
            $t->decimal('zisk_bdph', 12, 4);
        });
        Schema::create('titi_product_description', function (Blueprint $t) {
            $t->unsignedInteger('product_id')->primary();
            $t->string('name');
        });
        Schema::create('titi_product', function (Blueprint $t) {
            $t->unsignedInteger('product_id')->primary();
            $t->boolean('status')->default(1);
            $t->boolean('titi_eshop')->default(1);
            $t->decimal('mopcena', 10, 2)->default(5);
            $t->unsignedInteger('quantity')->default(10);
        });
        Schema::create('llm_visits', function (Blueprint $t) {
            $t->id();
            $t->string('source');
            $t->string('kind');
            $t->string('path');
            $t->unsignedSmallInteger('status')->nullable();
            $t->timestamp('created_at');
        });

        $visit = fn (string $key, string $channel, string $source, string $path, int $hoursAgo, int $status = 200) => [
            'visit_key' => $key, 'visitor_id' => 'v-'.$key, 'channel' => $channel, 'source' => $source, 'landing_path' => $path,
            'landing_status' => $status, 'pages' => 2, 'created_at' => now()->subHours($hoursAgo)->toDateTimeString(),
        ];
        DB::table('titi_visit')->insert([
            $visit('start', 'direct', 'direct', '/', 72),
            $visit('gpt1', 'ai', 'chatgpt', '/produkt/detail/10/taska', 5),
            $visit('gpt2', 'ai', 'chatgpt', '/produkt/detail/10/taska', 4),
            $visit('gem1', 'ai', 'gemini', '/produkty/skolske-tasky%2C-batohy', 30, 404),
            $visit('goo1', 'search', 'google', '/', 3),
            $visit('goo2', 'search', 'google', '/', 2),
        ]);
        DB::table('titi_visit_event')->insert([
            ['visit_key' => 'gpt1', 'action' => 'product', 'product_id' => 10, 'created_at' => now()],
            ['visit_key' => 'gpt1', 'action' => 'product', 'product_id' => 11, 'created_at' => now()],
            ['visit_key' => 'gpt1', 'action' => 'cart', 'product_id' => 10, 'created_at' => now()],
            ['visit_key' => 'gpt1', 'action' => 'checkout', 'product_id' => 0, 'created_at' => now()],
            ['visit_key' => 'gpt2', 'action' => 'product', 'product_id' => 10, 'created_at' => now()],
        ]);

        $order = fn (int $id, array $data = []) => [
            'order_id' => $id, 'customer_id' => 0, 'email' => "z{$id}@example.com", 'order_status_id' => 4, 'is_app_order' => 0,
            'date_added' => now()->subHour()->toDateTimeString(), ...$data,
        ];
        DB::table('titi_order')->insert([
            $order(50, ['email' => 'stary@example.com', 'date_added' => now()->subDays(20)->toDateTimeString()]), // pred meraním
            $order(100), // z ChatGPT, nový zákazník
            $order(101, ['email' => 'Stary@example.com']), // z Googla, predtým Gemini
            $order(102), // bez zdroja
            $order(103, ['order_status_id' => 1]), // z ChatGPT, nezaplatená
            $order(104, ['customer_id' => 2]), // interný účet
            $order(105, ['is_app_order' => 1]), // appka
        ]);
        foreach ([50 => 500, 100 => 30, 101 => 50, 102 => 20, 103 => 99, 104 => 99, 105 => 99] as $id => $total) {
            DB::table('titi_order_product')->insert([
                'order_id' => $id, 'product_id' => 10, 'name' => 'Taška', 'quantity' => 1, 'total' => $total, 'zisk_bdph' => $total / 10,
            ]);
        }
        DB::table('titi_visit_order')->insert([
            ['order_id' => 100, 'visit_key' => 'gpt1', 'ai_visit_key' => 'gpt1', 'created_at' => now()],
            ['order_id' => 101, 'visit_key' => 'goo1', 'ai_visit_key' => 'gem1', 'created_at' => now()],
            ['order_id' => 103, 'visit_key' => 'gpt2', 'ai_visit_key' => 'gpt2', 'created_at' => now()],
            ['order_id' => 104, 'visit_key' => 'gpt2', 'ai_visit_key' => 'gpt2', 'created_at' => now()],
        ]);
        DB::table('titi_product_description')->insert([['product_id' => 10, 'name' => 'Školská taška'], ['product_id' => 11, 'name' => 'Pero']]);
        DB::table('titi_product')->insert([['product_id' => 10], ['product_id' => 11], ['product_id' => 12]]);

        $bot = fn (string $source, string $path, int $status = 200, string $kind = 'bot') => [
            'source' => $source, 'kind' => $kind, 'path' => $path, 'status' => $status, 'created_at' => now()->subHour()->toDateTimeString(),
        ];
        DB::table('llm_visits')->insert([
            $bot('gptbot', '/produkt/detail/10/taska'),
            $bot('gptbot', '/produkt/detail/10/taska'),
            $bot('gptbot', '/produkt/detail/11'),
            $bot('chatgpt-user', '/produkty/skolske-tasky%2C-batohy'),
            $bot('oai-searchbot', '/produkt/detail/999/zmazany', 404),
            $bot('gemini', '/produkty/stara', 404, 'human'),
        ]);
    }

    private function page(string $query = '')
    {
        return $this->withSession(['analytics_authed' => true])->get('/ai-predaj'.$query)->assertOk();
    }

    public function test_requires_login(): void
    {
        $this->get('/ai-predaj')->assertRedirect(route('login'));
    }

    public function test_share_of_ai_counts_only_paid_web_orders_since_tracking_started(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('AiPredaj/Index')
            ->where('ready', true)
            // 30 € z AI zo 100 €; objednávka spred merania (500 €), nezaplatená, interná a z appky sa nerátajú
            ->where('predaj.suhrn.objednavok', 3)
            ->where('predaj.suhrn.trzba', 100)
            ->where('predaj.suhrn.ai_objednavok', 1)
            ->where('predaj.suhrn.ai_trzba', 30)
            ->where('predaj.suhrn.ai_zisk', 3)
            ->where('predaj.suhrn.podiel_trzieb', 30)
            ->where('predaj.suhrn.bez_zdroja', 1)
            ->where('predaj.suhrn.pomohla_objednavok', 1)
            ->where('predaj.suhrn.pomohla_trzba', 50)
            ->where('predaj.suhrn.ai_navstev', 3)
            ->where('predaj.suhrn.konverzia_ai', 33.3)
            ->where('predaj.suhrn.konverzia_ostatne', 33.3)
        );
    }

    public function test_ai_totals_for_a_period(): void
    {
        $totals = fn (string $from, string $to): array => app(AiSales::class)->aiTotals($from, $to);

        $this->assertSame(['ai_navstev' => 3, 'ai_objednavok' => 1, 'ai_trzba' => 30.0], $totals(now()->subDays(3)->toDateTimeString(), now()->toDateTimeString()));
        $this->assertSame(['ai_navstev' => 0, 'ai_objednavok' => 0, 'ai_trzba' => 0.0], $totals('2020-01-01 00:00:00', '2020-01-07 23:59:59'));
    }

    public function test_compares_channels_and_ai_tools(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('predaj.kanaly.0.key', 'search')
            ->where('predaj.kanaly.0.podiel', 50)
            ->where('predaj.kanaly.0.novi', 0) // stary@example.com kúpil už predtým
            ->where('predaj.kanaly.1.key', 'ai')
            ->where('predaj.kanaly.1.produkt', 2)
            ->where('predaj.kanaly.1.kosik', 1)
            ->where('predaj.kanaly.1.pokladna', 1)
            ->where('predaj.kanaly.1.novi', 100)
            ->where('predaj.kanaly.2.key', 'unknown')
            ->where('predaj.kanaly.2.navstev', 0)
            ->where('predaj.kanaly.2.konverzia', null)
            ->where('predaj.kanaly.3.key', 'direct')
            ->has('predaj.nastroje', 2)
            ->where('predaj.nastroje.0.label', 'ChatGPT')
            ->where('predaj.nastroje.0.navstev', 2)
            ->where('predaj.nastroje.0.konverzia', 50)
            ->where('predaj.nastroje.1.label', 'Gemini')
        );
    }

    public function test_lists_orders_landing_pages_and_products(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('predaj.objednavky', 2)
            ->where('predaj.objednavky.0.order_id', 101)
            ->where('predaj.objednavky.0.priamo', false)
            ->where('predaj.objednavky.0.nastroj', 'Gemini')
            ->where('predaj.objednavky.0.vstup', '/produkty/skolske-tasky,-batohy')
            ->where('predaj.objednavky.0.hodin', 29)
            ->where('predaj.objednavky.1.order_id', 100)
            ->where('predaj.objednavky.1.priamo', true)
            ->where('predaj.objednavky.1.novy', true)
            ->where('predaj.objednavky.1.produkty', ['Taška'])
            ->where('predaj.vstupne.0.path', '/produkt/detail/10/taska')
            ->where('predaj.vstupne.0.navstev', 2)
            ->where('predaj.vstupne.0.kosik', 1)
            ->where('predaj.vstupne.0.objednavok', 1)
            ->where('predaj.vstupne.0.chyba', false)
            ->where('predaj.vstupne.1.chyba', true)
            ->where('predaj.produkty.0.nazov', 'Školská taška')
            ->where('predaj.produkty.0.pozrelo', 2)
            ->where('predaj.produkty.0.kosik', 1)
            ->where('predaj.produkty.0.kusov', 1)
            ->where('predaj.produkty.1.nazov', 'Pero')
        );
    }

    /** @param list<array{0: string, 1: string|null, 2: int, 3?: int}> $pages cesta, hľadaný text, sekunda od začiatku, HTTP stav */
    private function browse(string $visit, array $pages): void
    {
        $start = DB::table('titi_visit')->where('visit_key', $visit)->value('created_at');

        foreach ($pages as $i => $page) {
            DB::table('titi_visit_page')->insert([
                'visit_key' => $visit, 'page_no' => $i + 1, 'path' => $page[0], 'keyword' => $page[1],
                'status' => $page[3] ?? 200, 'created_at' => date('Y-m-d H:i:s', strtotime($start) + $page[2]),
            ]);
        }
    }

    public function test_shows_the_path_of_every_ai_visitor(): void
    {
        DB::table('titi_category_description')->insert(['category_id' => 1, 'name' => 'ŠKOLSKÉ TAŠKY, BATOHY']);
        $this->browse('gpt2', [
            ['/produkty/skolske-tasky%2C-batohy', null, 0],
            ['/produkty/skolske-tasky%2C-batohy', null, 5], // obnovená stránka nie je nový krok
            ['/search', 'pero', 32],
            ['/produkt/detail/11/pero', null, 40],
            ['/blog/ako-vybrat-tasku', null, 200, 404],
        ]);
        DB::table('titi_visit_event')->insert([
            'visit_key' => 'gpt2', 'action' => 'cart', 'product_id' => 11,
            'created_at' => date('Y-m-d H:i:s', strtotime(DB::table('titi_visit')->where('visit_key', 'gpt2')->value('created_at')) + 100),
        ]);
        DB::table('titi_visit_order')->where('visit_key', 'gpt2')->delete();

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cesty.navstevy', 3) // len ľudia z AI, najnovší hore
            ->where('cesty.navstevy.0.nastroj', 'ChatGPT')
            ->where('cesty.navstevy.0.zariadenie', 'mobile')
            ->where('cesty.navstevy.0.vysledok', 'kosik')
            ->where('cesty.navstevy.0.kroky', fn ($steps) => collect($steps)->map(fn ($step) => [$step['typ'], $step['nazov'], $step['sekund'], $step['chyba']])->all() === [
                ['kategoria', 'Školské tašky, batohy', 32, false],
                ['hladanie', 'pero', 8, false],
                ['produkt', 'Pero', 160, false],
                ['kosik', 'Pero', null, false],
                ['stranka', 'Blog: Ako vybrat tasku', null, true],
            ])
            ->where('cesty.navstevy.0.kroky.0.path', '/produkty/skolske-tasky,-batohy')
            // Kategórie a stránky bez produktov a hľadaní
            ->where('cesty.stranky', fn ($rows) => collect($rows)->pluck('navstev', 'nazov')->all() == ['Školské tašky, batohy' => 1, 'Blog: Ako vybrat tasku' => 1])
            ->where('cesty.hladania', fn ($rows) => collect($rows)->all() == [['hladane' => 'pero', 'navstev' => 1]])
        );
    }

    public function test_visits_from_before_the_page_table_show_at_least_the_first_page(): void
    {
        Schema::drop('titi_visit_page');

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cesty.navstevy.0.vysledok', 'nezaplatena')
            ->where('cesty.navstevy.0.objednavka', 103)
            ->where('cesty.navstevy.0.kroky.0.nazov', 'Školská taška')
            ->where('cesty.navstevy.1.vysledok', 'objednavka')
            ->where('cesty.navstevy.1.objednavka', 100)
            ->where('cesty.navstevy.2.nastroj', 'Gemini')
            ->where('cesty.navstevy.2.vysledok', 'objednavka') // kúpil neskôr cez Google
            ->where('cesty.navstevy.2.kroky.0.nazov', 'Skolske tasky, batohy')
            ->where('cesty.navstevy.2.kroky.0.chyba', true)
            ->where('cesty.stranky', [])
            ->where('cesty.hladania', [])
        );
    }

    public function test_months_start_with_the_measurement(): void
    {
        $this->page('?date_from='.now()->subDays(60)->toDateString().'&date_to='.now()->toDateString())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('predaj.suhrn.trzba', 100)
                ->where('mesiace', fn ($months) => collect($months)->sum('objednavok') === 3
                    && collect($months)->sum('ai_navstev') === 3
                    && collect($months)->sum('ai_pomohla') === 1)
            );
    }

    public function test_shows_what_ai_crawlers_read(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('crawlery.roboty', 3)
            ->where('crawlery.roboty.0.label', 'GPTBot (OpenAI)')
            ->where('crawlery.roboty.0.ucel', 'ucenie')
            ->where('crawlery.roboty.0.navstev', 3)
            ->where('crawlery.roboty.0.stranok', 2)
            ->where('crawlery.roboty', fn ($bots) => collect($bots)->pluck('ucel', 'source')->all() == [
                'gptbot' => 'ucenie', 'chatgpt-user' => 'otazka', 'oai-searchbot' => 'vyhladavanie',
            ])
            ->has('crawlery.otazky', 1)
            ->where('crawlery.otazky.0.path', '/produkty/skolske-tasky,-batohy')
            ->has('crawlery.chyby', 2)
            ->where('crawlery.pokrytie.produktov', 3)
            ->where('crawlery.pokrytie.produktov_v_eshope', 3)
            ->where('crawlery.pokrytie.kategorii', 2)
            ->where('crawlery.pokrytie.neprecitane', ['/produkty/pisanie'])
        );
    }

    public function test_page_waits_for_eshop_tables_but_shows_crawlers(): void
    {
        Schema::drop('titi_visit_order');
        Schema::table('llm_visits', fn (Blueprint $t) => $t->dropColumn('status'));

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ready', false)
            ->where('predaj', null)
            ->where('crawlery.chyby', null)
            ->where('crawlery.roboty.0.chyb', null)
            ->has('crawlery.roboty', 3)
        );
    }

    public function test_page_works_before_the_first_visit_and_without_sitemap(): void
    {
        DB::table('titi_visit')->delete();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('', 500)]);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ready', true)
            ->where('meranieOd', null)
            ->where('predaj', null)
            ->where('cesty', null)
            ->where('crawlery.pokrytie.kategorii', null)
        );
    }
}
