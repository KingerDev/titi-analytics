<?php

namespace Tests\Feature;

use App\Services\AiProfitability;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * AI – náklady a výnosy: presné náklady po funkciách, údržba, fixné náklady rozpočítané
 * na obdobie, zisk z objednávok po kliku v chate / AI výsledkoch / sprievodcovi a zladenie
 * s faktúrou OpenAI. Tabuľky e-shopu test vytvára v sqlite (analytika nemá migrácie).
 */
class AiRentabilitaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-11-20 12:00:00');
        config()->set('analytics.usd_eur', 0.5);
        config()->set('analytics.excluded_customer_ids', [2]);

        Schema::create('ai_conversation_logs', function (Blueprint $t) {
            $t->id();
            $t->string('thread_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->decimal('ai_cost', 12, 8)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('titi_chat_order', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('order_id');
            $t->unsignedInteger('product_id');
            $t->unsignedBigInteger('conversation_log_id');
            $t->unsignedInteger('quantity');
            $t->decimal('total', 12, 4);
            $t->decimal('zisk', 12, 4);
        });
        Schema::create('titi_search_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('results_count')->default(0);
            $t->decimal('ai_cost', 10, 6)->nullable();
            $t->string('visitor_id')->nullable();
            $t->boolean('ai_holdout')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('titi_search_order', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('order_id');
            $t->unsignedBigInteger('search_log_id');
            $t->string('source');
            $t->decimal('total', 12, 4);
            $t->decimal('zisk', 12, 4);
        });
        Schema::create('titi_visitor_order', function (Blueprint $t) {
            $t->unsignedInteger('order_id')->primary();
            $t->string('visitor_id');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('titi_order', function (Blueprint $t) {
            $t->unsignedInteger('order_id')->primary();
            $t->unsignedInteger('customer_id');
            $t->unsignedInteger('order_status_id');
        });
        Schema::create('titi_order_product', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('order_id');
            $t->decimal('zisk_bdph', 12, 4);
        });
        Schema::create('titi_ai_usage_log', function (Blueprint $t) {
            $t->id();
            $t->string('job');
            $t->decimal('cost_usd', 10, 6);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('titi_ai_fixed_cost', function (Blueprint $t) {
            $t->id();
            $t->string('polozka');
            $t->decimal('suma', 10, 2);
            $t->char('mena', 3);
            $t->char('od', 7);
            $t->char('do', 7)->nullable();
            $t->timestamps();
        });
        Schema::create('titi_ai_openai_invoice', function (Blueprint $t) {
            $t->char('mesiac', 7)->primary();
            $t->decimal('suma_usd', 10, 2);
            $t->timestamps();
        });

        $day = '2026-11-15 10:00:00';
        DB::table('ai_conversation_logs')->insert([
            ['id' => 1, 'thread_id' => 'user_50_a', 'user_id' => 50, 'ai_cost' => 0.006, 'created_at' => $day],
            ['id' => 2, 'thread_id' => 'user_2_b', 'user_id' => 2, 'ai_cost' => 0.004, 'created_at' => $day], // interný účet – náklad sa ráta
            ['id' => 3, 'thread_id' => 'user_50_a', 'user_id' => 50, 'ai_cost' => 0.010, 'created_at' => '2026-10-10 10:00:00'],
        ]);
        DB::table('titi_search_log')->insert([
            ['id' => 1, 'results_count' => 0, 'ai_cost' => 0.02, 'visitor_id' => 'v1', 'ai_holdout' => 0, 'created_at' => $day],
            ['id' => 2, 'results_count' => 5, 'ai_cost' => 0, 'visitor_id' => 'v2', 'ai_holdout' => 0, 'created_at' => $day],
        ]);
        DB::table('titi_order')->insert([
            ['order_id' => 100, 'customer_id' => 50, 'order_status_id' => 4],
            ['order_id' => 101, 'customer_id' => 2, 'order_status_id' => 4],  // interný
            ['order_id' => 102, 'customer_id' => 51, 'order_status_id' => 1], // nezaplatená
            ['order_id' => 103, 'customer_id' => 52, 'order_status_id' => 4],
        ]);
        DB::table('titi_chat_order')->insert([
            ['order_id' => 100, 'product_id' => 10, 'conversation_log_id' => 1, 'quantity' => 1, 'total' => 20, 'zisk' => 6],
            ['order_id' => 101, 'product_id' => 11, 'conversation_log_id' => 2, 'quantity' => 1, 'total' => 9, 'zisk' => 3],
            ['order_id' => 102, 'product_id' => 12, 'conversation_log_id' => 1, 'quantity' => 1, 'total' => 9, 'zisk' => 3],
        ]);
        DB::table('titi_search_order')->insert([
            ['order_id' => 103, 'search_log_id' => 1, 'source' => 'ai', 'total' => 10, 'zisk' => 4],
            ['order_id' => 103, 'search_log_id' => 2, 'source' => 'guide', 'total' => 5, 'zisk' => 2],
            ['order_id' => 103, 'search_log_id' => 2, 'source' => 'web', 'total' => 50, 'zisk' => 20], // bežné hľadanie nie je AI
        ]);
        DB::table('titi_ai_usage_log')->insert([
            ['job' => 'product_sync', 'cost_usd' => 0.4, 'created_at' => $day],
            ['job' => 'quality_check', 'cost_usd' => 0.2, 'created_at' => $day],
        ]);
        DB::table('titi_ai_fixed_cost')->insert([
            ['polozka' => 'Pinecone', 'suma' => 30, 'mena' => 'USD', 'od' => '2026-01', 'do' => null],
            ['polozka' => 'Redis', 'suma' => 10, 'mena' => 'EUR', 'od' => '2026-12', 'do' => null], // ešte neplatí
        ]);
        DB::table('titi_ai_openai_invoice')->insert(['mesiac' => '2026-11', 'suma_usd' => 1.0]);
    }

    private function page(array $query = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])
    {
        return $this->withSession(['analytics_authed' => true])->get(route('ai-naklady', $query));
    }

    public function test_requires_login(): void
    {
        $this->get('/ai-naklady')->assertRedirect(route('login'));
    }

    public function test_costs_and_profit_by_feature(): void
    {
        $this->page()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('AiRentabilita/Index')
            ->where('pripravene', ['chat' => true, 'naklady' => true])
            // chat: (0,006 + 0,004) $ × 0,5; zisk len zaplatená objednávka mimo interných účtov
            ->where('funkcie.0.key', 'chat')
            ->where('funkcie.0.naklady', 0.01)
            ->where('funkcie.0.objednavok', 1)
            ->where('funkcie.0.zisk', 6)
            ->where('funkcie.0.bilancia', 5.99)
            ->where('funkcie.1.key', 'zachrana')
            ->where('funkcie.1.naklady', 0.01)
            ->where('funkcie.1.zisk', 4)
            ->where('funkcie.2.key', 'sprievodca')
            ->where('funkcie.2.naklady', 0)
            ->where('funkcie.2.zisk', 2)
            ->where('udrzba', [
                ['job' => 'product_sync', 'label' => 'Nočná aktualizácia produktov', 'naklady' => 0.2, 'naklady_usd' => 0.4],
                ['job' => 'quality_check', 'label' => 'Kontrolné otázky chatu', 'naklady' => 0.1, 'naklady_usd' => 0.2],
            ])
            // Pinecone 30 $ × 0,5 za celý november; Redis ešte neplatí
            ->where('fixne', [['polozka' => 'Pinecone', 'naklady' => 15]])
            ->where('spolu.naklady', 15.32)
            ->where('spolu.zisk', 12)
            ->where('spolu.bilancia', -3.32)
            ->where('spolu.zisk_na_euro', 0.78)
        );
    }

    public function test_review_moderation_is_counted_as_maintenance(): void
    {
        Schema::create('titi_product_review', function (Blueprint $t) {
            $t->id('review_id');
            $t->decimal('ai_cost', 10, 6)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        DB::table('titi_product_review')->insert([
            ['ai_cost' => 0.03, 'created_at' => '2026-11-15 10:00:00'],
            ['ai_cost' => 0.01, 'created_at' => '2026-11-16 10:00:00'],
            ['ai_cost' => null, 'created_at' => '2026-11-16 10:00:00'], // len hviezdičky – AI sa nevolala
            ['ai_cost' => 0.5, 'created_at' => '2026-10-10 10:00:00'],  // mimo obdobia
        ]);

        $this->page()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('udrzba.2', ['job' => 'review_moderation', 'label' => 'Kontrola recenzií', 'naklady' => 0.02, 'naklady_usd' => 0.04])
            ->where('spolu.naklady', 15.34)
            ->where('mesiace.0.openai_zapisane_usd', 0.67)
        );
    }

    public function test_fixed_costs_are_prorated_to_the_period(): void
    {
        $fixed = (new AiProfitability(0.5))->fixedCostsEur('2026-11-01 00:00:00', '2026-11-15 23:59:59');

        $this->assertSame(['Pinecone' => 7.5], $fixed); // 15 z 30 dní

        $twoMonths = (new AiProfitability(1.0))->fixedCostsEur('2026-11-16 00:00:00', '2026-12-31 23:59:59');
        $this->assertSame(['Pinecone' => 45.0, 'Redis' => 10.0], $twoMonths);
    }

    public function test_months_compare_recorded_openai_costs_with_the_invoice(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mesiace.0.mesiac', '2026-11')
            // zapísané: chat 0,01 + záchrana 0,02 + údržba 0,6 = 0,63 $
            ->where('mesiace.0.openai_zapisane_usd', 0.63)
            ->where('mesiace.0.openai_faktura_usd', 1)
            ->where('mesiace.0.rozdiel_usd', 0.37)
            ->where('mesiace.1.mesiac', '2026-10')
            ->where('mesiace.1.openai_zapisane_usd', 0.01)
            ->where('mesiace.1.openai_faktura_usd', null)
        );
    }

    public function test_page_works_before_the_sql_is_applied(): void
    {
        Schema::drop('titi_chat_order');
        Schema::drop('titi_ai_fixed_cost');
        Schema::drop('titi_ai_openai_invoice');
        Schema::table('ai_conversation_logs', fn (Blueprint $t) => $t->dropColumn('ai_cost'));

        $this->page()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pripravene', ['chat' => false, 'naklady' => false])
            ->where('funkcie.0.naklady', 0)
            ->where('funkcie.0.zisk', 0)
            ->where('fixne', [])
            ->where('fixneZoznam', [])
        );
    }

    public function test_adds_and_removes_fixed_costs_and_saves_the_invoice(): void
    {
        $this->withSession(['analytics_authed' => true])
            ->post(route('ai-naklady.fixne.store'), ['polozka' => 'Server agenta', 'suma' => 12.5, 'mena' => 'EUR', 'od' => '2026-11'])
            ->assertRedirect();
        $this->assertDatabaseHas('titi_ai_fixed_cost', ['polozka' => 'Server agenta', 'od' => '2026-11', 'do' => null]);

        $this->withSession(['analytics_authed' => true])
            ->post(route('ai-naklady.fixne.store'), ['polozka' => '', 'suma' => 'x', 'mena' => 'CZK', 'od' => '11/2026', 'do' => '2026-01'])
            ->assertSessionHasErrors(['polozka', 'suma', 'mena', 'od']);

        $id = DB::table('titi_ai_fixed_cost')->where('polozka', 'Server agenta')->value('id');
        $this->withSession(['analytics_authed' => true])->delete(route('ai-naklady.fixne.destroy', $id))->assertRedirect();
        $this->assertDatabaseMissing('titi_ai_fixed_cost', ['id' => $id]);

        $this->withSession(['analytics_authed' => true])
            ->post(route('ai-naklady.faktura.store'), ['mesiac' => '2026-11', 'suma_usd' => 2.4])
            ->assertRedirect();
        $this->assertSame(1, DB::table('titi_ai_openai_invoice')->count());
        $this->assertEquals(2.4, DB::table('titi_ai_openai_invoice')->value('suma_usd'));
    }
}
