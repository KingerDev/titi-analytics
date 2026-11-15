<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Stránka Sprievodca nákupom: karta ukázaná → otvorená → košík → objednávka.
 * Tabuľky e-shopu test vytvára v sqlite (analytika nemá migrácie).
 */
class SprievodcaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('analytics.excluded_customer_ids', [2]);

        Schema::create('titi_search_log', function (Blueprint $t) {
            $t->id();
            $t->string('query');
            $t->unsignedInteger('results_count');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('titi_search_event', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('search_log_id');
            $t->unsignedInteger('product_id');
            $t->string('source');
            $t->string('action');
        });
        Schema::create('titi_search_order', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('order_id');
            $t->unsignedInteger('product_id');
            $t->unsignedBigInteger('search_log_id');
            $t->string('source');
            $t->unsignedInteger('quantity');
            $t->decimal('total', 12, 4);
            $t->decimal('zisk', 12, 4);
        });
        Schema::create('titi_order', function (Blueprint $t) {
            $t->unsignedInteger('order_id')->primary();
            $t->unsignedInteger('customer_id');
            $t->unsignedInteger('order_status_id');
        });
        Schema::create('titi_product_description', function (Blueprint $t) {
            $t->unsignedInteger('product_id')->primary();
            $t->string('name');
        });

        $hour = now()->subHour()->toDateTimeString();
        DB::table('titi_search_log')->insert([
            ['id' => 1, 'query' => 'baliaci papier', 'results_count' => 9, 'created_at' => $hour], // celá cesta až po objednávku
            ['id' => 2, 'query' => 'baliaci papier', 'results_count' => 9, 'created_at' => $hour], // len videl kartu
            ['id' => 3, 'query' => 'stuha', 'results_count' => 5, 'created_at' => $hour],          // otvoril, nič nevybral
            ['id' => 4, 'query' => 'vianoce', 'results_count' => 5, 'created_at' => $hour],        // nezaplatená a interná objednávka
            ['id' => 5, 'query' => 'baliaci papier', 'results_count' => 9, 'created_at' => now()->subYear()->toDateTimeString()], // mimo obdobia
        ]);
        DB::table('titi_search_event')->insert([
            ['search_log_id' => 1, 'product_id' => 0, 'source' => 'guide', 'action' => 'show'],
            ['search_log_id' => 1, 'product_id' => 0, 'source' => 'guide', 'action' => 'open'],
            ['search_log_id' => 1, 'product_id' => 10, 'source' => 'guide', 'action' => 'cart'],
            ['search_log_id' => 1, 'product_id' => 11, 'source' => 'guide', 'action' => 'cart'],
            ['search_log_id' => 1, 'product_id' => 12, 'source' => 'web', 'action' => 'cart'], // bežný výsledok – nie sprievodca
            ['search_log_id' => 2, 'product_id' => 0, 'source' => 'guide', 'action' => 'show'],
            ['search_log_id' => 3, 'product_id' => 0, 'source' => 'guide', 'action' => 'show'],
            ['search_log_id' => 3, 'product_id' => 0, 'source' => 'guide', 'action' => 'open'],
            ['search_log_id' => 4, 'product_id' => 0, 'source' => 'guide', 'action' => 'show'],
            ['search_log_id' => 4, 'product_id' => 0, 'source' => 'guide', 'action' => 'open'],
            ['search_log_id' => 4, 'product_id' => 10, 'source' => 'guide', 'action' => 'cart'],
            ['search_log_id' => 5, 'product_id' => 0, 'source' => 'guide', 'action' => 'show'],
        ]);
        DB::table('titi_order')->insert([
            ['order_id' => 100, 'customer_id' => 50, 'order_status_id' => 4],
            ['order_id' => 101, 'customer_id' => 51, 'order_status_id' => 1], // nezaplatená
            ['order_id' => 102, 'customer_id' => 2, 'order_status_id' => 4],  // interný účet
        ]);
        DB::table('titi_search_order')->insert([
            ['order_id' => 100, 'product_id' => 10, 'search_log_id' => 1, 'source' => 'guide', 'quantity' => 2, 'total' => 5, 'zisk' => 2],
            ['order_id' => 100, 'product_id' => 11, 'search_log_id' => 1, 'source' => 'guide', 'quantity' => 1, 'total' => 3, 'zisk' => 1.5],
            ['order_id' => 100, 'product_id' => 12, 'search_log_id' => 1, 'source' => 'web', 'quantity' => 1, 'total' => 9, 'zisk' => 4],
            ['order_id' => 101, 'product_id' => 10, 'search_log_id' => 4, 'source' => 'guide', 'quantity' => 1, 'total' => 2, 'zisk' => 1],
            ['order_id' => 102, 'product_id' => 10, 'search_log_id' => 4, 'source' => 'guide', 'quantity' => 1, 'total' => 2, 'zisk' => 1],
        ]);
        DB::table('titi_product_description')->insert([['product_id' => 10, 'name' => 'Papier darčekový']]);
    }

    public function test_requires_login(): void
    {
        $this->get('/vyhladavanie/sprievodca')->assertRedirect(route('login'));
    }

    public function test_funnel_from_card_to_paid_order(): void
    {
        $this->withSession(['analytics_authed' => true])
            ->get('/vyhladavanie/sprievodca')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Vyhladavanie/Sprievodca')
                ->where('ready', true)
                ->where('funnel.zobrazene', 4)
                ->where('funnel.otvorene', 3)
                ->where('funnel.kosik', 2)
                ->where('funnel.produktov_v_kosiku', 3)
                // len zaplatená objednávka 100 a len riadky zo sprievodcu
                ->where('funnel.objednane', 1)
                ->where('funnel.objednavok', 1)
                ->where('funnel.kusov', 3)
                ->where('funnel.trzba', 8)
                ->where('funnel.zisk', 3.5)
                ->where('hladania.0.query', 'baliaci papier')
                ->where('hladania.0.zobrazene', 2)
                ->where('hladania.0.otvorene', 1)
                ->where('hladania.0.kosik', 1)
                ->where('hladania.0.zisk', 3.5)
                ->has('hladania', 3)
                ->where('produkty.0.name', 'Papier darčekový')
                ->where('produkty.0.pocet', 2)
                ->where('produkty.1.name', '#11')
            );
    }

    public function test_page_waits_for_eshop_tables(): void
    {
        Schema::drop('titi_search_order');

        $this->withSession(['analytics_authed' => true])
            ->get('/vyhladavanie/sprievodca')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ready', false));
    }
}
