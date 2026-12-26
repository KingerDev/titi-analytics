<?php

namespace Tests\Feature;

use App\Services\AiVisibility;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Týždenné meranie AI viditeľnosti (ai-visibility:measure) a stránka s výsledkami.
 */
class AiViditelnostMeranieTest extends TestCase
{
    private const API = 'https://api.dataforseo.com/v3/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.ssr.enabled', false);
        config()->set('services.dataforseo', ['login' => 'skuska', 'password' => 'tajne']);
        config()->set('ai_visibility.questions', ['Tašky' => ['Kde kúpim tašku?', 'Aká taška je dobrá?'], 'Predajne' => ['Papiernictvo v Bystrici?']]);
        Http::preventStrayRequests();
        $this->travelTo('2027-01-04 02:00:00');

        Schema::create('titi_ai_answer', function (Blueprint $t) {
            $t->id();
            $t->date('measured_on');
            $t->unsignedSmallInteger('question_no');
            $t->string('question');
            $t->string('topic');
            $t->string('engine');
            $t->string('status');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('task_id')->nullable();
            $t->string('error')->nullable();
            $t->text('answer')->nullable();
            $t->text('brands')->nullable();
            $t->unsignedTinyInteger('position')->nullable();
            $t->boolean('cited')->default(false);
            $t->text('sources')->nullable();
            $t->decimal('cost', 8, 5)->default(0);
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->unique(['measured_on', 'question_no', 'engine']);
        });
    }

    public function test_it_queues_questions_and_collects_the_answers_later(): void
    {
        $ready = false;
        $this->fakeApi(function (string $engine) use (&$ready): array {
            return $ready ? $this->task(['markdown' => 'Titi a [ŠEVT](https://www.sevt.sk/)', 'sources' => [['url' => 'https://titi.shopweb.sk/a']]]) : ['status_code' => 40602, 'status_message' => 'Task In Queue.'];
        });

        $this->artisan('ai-visibility:measure', ['--start' => true])->expectsOutputToContain('Čaká sa ešte na 12 odpovedí')->assertSuccessful();

        // 3 otázky × 5 nástrojov; Perplexity front nemá, tak odpovie hneď
        $this->assertSame(15, DB::table('titi_ai_answer')->count());
        $this->assertSame(3, DB::table('titi_ai_answer')->where('engine', 'perplexity')->where('status', 'done')->count());
        Http::assertSentCount(4 + 3);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'serp/google/organic/task_post'
            && count($request->data()) === 3
            && $request->data()[0]['keyword'] === 'Kde kúpim tašku?'
            && $request->data()[0]['load_async_ai_overview'] === true);

        $this->artisan('ai-visibility:measure')->expectsOutputToContain('Čaká sa ešte na 12 odpovedí');
        $this->assertCount(4, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/task_post'))); // znova neplatíme

        $ready = true;
        $this->artisan('ai-visibility:measure')->expectsOutputToContain('Čaká sa ešte na 0 odpovedí');

        $answer = DB::table('titi_ai_answer')->where('engine', 'chatgpt')->where('question_no', 3)->first();
        $this->assertSame(['done', 'Predajne', 'Papiernictvo v Bystrici?', 1], [$answer->status, $answer->topic, $answer->question, (int) $answer->position]);
        $this->assertSame('["Titi Papiernictvo","ŠEVT"]', $answer->brands);
        $this->assertSame('["https://titi.shopweb.sk/a"]', $answer->sources);
        $this->assertTrue((bool) $answer->cited);
        $this->assertEqualsWithDelta(12 * 0.0012 + 3 * 0.006, DB::table('titi_ai_answer')->sum('cost'), 0.00001);

        // ten istý deň sa hotové otázky druhýkrát neplatia
        $sent = count(Http::recorded());
        $this->artisan('ai-visibility:measure', ['--start' => true])->assertSuccessful();
        Http::assertSentCount($sent);
        $this->assertSame(15, DB::table('titi_ai_answer')->count());
    }

    public function test_a_failed_question_is_asked_three_times_and_can_be_started_again(): void
    {
        $fails = true;
        $this->fakeApi(function (string $engine) use (&$fails): array {
            return $fails && $engine === 'ai_mode' ? ['status_code' => 40101, 'status_message' => 'Internal SE Server Error.'] : $this->task(['markdown' => 'Nič', 'items' => null]);
        });

        $this->artisan('ai-visibility:measure', ['--start' => true]);
        foreach (range(1, 5) as $run) {
            $this->artisan('ai-visibility:measure');
        }

        $this->assertSame(3, DB::table('titi_ai_answer')->where('status', 'failed')->count());
        $failed = DB::table('titi_ai_answer')->where('status', 'failed')->first();
        $this->assertSame(['ai_mode', 3, 'Internal SE Server Error.'], [$failed->engine, (int) $failed->attempts, $failed->error]);
        $this->assertCount(3, Http::recorded(fn (Request $request): bool => $request->url() === self::API.'serp/google/ai_mode/task_post'));

        $fails = false;
        $this->artisan('ai-visibility:measure', ['--start' => true]);
        $this->artisan('ai-visibility:measure');
        $this->assertSame(15, DB::table('titi_ai_answer')->where('status', 'done')->count());
        $this->assertNull(DB::table('titi_ai_answer')->where('engine', 'ai_mode')->value('answer'));
    }

    public function test_without_credit_the_questions_fail_instead_of_waiting_forever(): void
    {
        Http::fake(['*' => Http::response(['status_code' => 40200, 'status_message' => 'Payment Required.'], 402)]);

        $this->artisan('ai-visibility:measure', ['--start' => true]);
        $this->artisan('ai-visibility:measure');
        $this->artisan('ai-visibility:measure')->expectsOutputToContain('Čaká sa ešte na 0 odpovedí');

        $this->assertSame(15, DB::table('titi_ai_answer')->where('status', 'failed')->where('error', 'Payment Required.')->count());
    }

    public function test_an_answer_that_never_comes_is_given_up(): void
    {
        $this->fakeApi(fn (string $engine): array => ['status_code' => 40602, 'status_message' => 'Task In Queue.']);
        $this->artisan('ai-visibility:measure', ['--start' => true]);

        $this->travel(7)->hours();
        $this->artisan('ai-visibility:measure')->expectsOutputToContain('Čaká sa ešte na 0 odpovedí');

        $this->assertSame(12, DB::table('titi_ai_answer')->where('status', 'failed')->where('error', 'Odpoveď neprišla do 6 hodín.')->count());
    }

    public function test_it_does_not_pay_without_credentials_table_or_when_it_already_runs(): void
    {
        Http::fake();

        $lock = Cache::lock('ai-visibility', 60);
        $lock->get();
        $this->artisan('ai-visibility:measure', ['--start' => true])->expectsOutputToContain('práve beží')->assertSuccessful();
        $lock->release();

        config()->set('services.dataforseo.login', null);
        $this->artisan('ai-visibility:measure', ['--start' => true])->expectsOutputToContain('Chýba DATAFORSEO_LOGIN')->assertFailed();

        config()->set('services.dataforseo.login', 'skuska');
        Schema::drop('titi_ai_answer');
        $this->artisan('ai-visibility:measure', ['--start' => true])->expectsOutputToContain('Chýba tabuľka')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_the_page_needs_login_and_explains_what_is_missing(): void
    {
        $this->get('/ai-viditelnost')->assertRedirect(route('login'));
        $this->get('/ai-viditelnost/odpovede?datum=2027-01-04&otazka=1')->assertRedirect(route('login'));

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('AiViditelnost/Index')->where('ready', true)->where('configured', true)->where('merania', [])->where('vysledky', null));

        Schema::drop('titi_ai_answer');
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('ready', false)->where('vysledky', null));
        $this->withSession(['analytics_authed' => true])->getJson('/ai-viditelnost/odpovede?datum=2027-01-04&otazka=1')->assertNotFound();
    }

    public function test_shares_are_counted_only_from_real_answers_and_compared_with_the_previous_week(): void
    {
        $this->measured('2026-12-28', 1, 'chatgpt', ['ŠEVT']);
        $this->measured('2026-12-28', 1, 'gemini', ['Titi Papiernictvo']);
        $this->measured('2027-01-04', 1, 'chatgpt', ['ŠEVT', 'Titi Papiernictvo'], ['https://www.sevt.sk/a', 'https://www.sevt.sk/b', 'https://titi.shopweb.sk/produkty/ta%C5%A1ky?utm_source=chatgpt.com']);
        $this->measured('2027-01-04', 1, 'gemini', ['Titi Papiernictvo'], ['https://titi.sk/produkty/tašky', 'https://www.sevt.sk/a']);
        $this->measured('2027-01-04', 2, 'chatgpt', ['ŠEVT']);
        $this->measured('2027-01-04', 2, 'gemini', []);
        $this->measured('2027-01-04', 2, 'ai_overviews', [], [], ['answer' => null]);
        $this->measured('2027-01-04', 2, 'ai_mode', [], [], ['answer' => null, 'status' => 'failed', 'error' => 'Chyba']);
        $this->measured('2027-01-04', 3, 'ai_mode', [], [], ['answer' => null, 'status' => 'waiting']);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('merania', ['2027-01-04', '2026-12-28'])
            ->where('datum', '2027-01-04')
            ->where('vysledky.suhrn', [
                'otazok' => 3, 'otazok_titi' => 1, 'odpovedi' => 4, 'zmienok' => 2, 'podiel' => 50, 'poradie' => 1.5,
                'citovane' => 2, 'nezobrazene' => 1, 'caka' => 1, 'chyb' => 1, 'cena' => 0.09,
            ])
            ->where('vysledky.predtym.podiel', 50)
            ->where('vysledky.nastroje.0.label', 'ChatGPT')
            ->where('vysledky.nastroje.0.konkurent', ['nazov' => 'ŠEVT', 'zmienok' => 2])
            ->where('vysledky.nastroje.2.podiel', null)
            ->has('vysledky.skupiny', 2)
            ->where('vysledky.znacky.0.key', 'Titi Papiernictvo')
            ->where('vysledky.znacky.0.podiel', 50)
            ->where('vysledky.znacky.1', ['key' => 'ŠEVT', 'zmienok' => 2, 'podiel' => 50, 'podiel_predtym' => 50, 'poradie' => 1])
            ->where('vysledky.zdroje.0', ['key' => 'sevt.sk', 'odpovedi' => 2, 'nas' => false])
            ->where('vysledky.stranky', [['path' => '/produkty/tašky', 'odpovedi' => 2, 'nastroje' => ['ChatGPT', 'Gemini']]])
            ->where('vysledky.otazky.1.nastroje.ai_overviews.stav', 'empty')
            ->where('vysledky.otazky.0.nastroje.chatgpt.poradie', 2)
            ->missing('vysledky.otazky.0.nastroje.chatgpt.text')
            ->has('tyzdne', 2)
            ->where('tyzdne.0.ai_trzba', null) // meranie predaja tu tabuľky nemá
        );

        $this->page('?datum=2026-12-28')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('datum', '2026-12-28')->where('vysledky.suhrn.odpovedi', 2)->where('vysledky.predtym', null));
        $this->page('?datum=nezmysel')->assertInertia(fn (AssertableInertia $page) => $page->where('datum', '2027-01-04'));
    }

    public function test_the_whole_answer_is_readable_text(): void
    {
        $this->measured('2027-01-04', 1, 'ai_mode', ['ŠEVT'], ['https://www.sevt.sk/a'], [
            'answer' => "### Tašky\n\n* **[ŠEVT](https://www.sevt.sk/a)** má výber.\u{2060}Ševt +2[[1]](https://www.sevt.sk/a)\n\n\n\n1\\. Aj [Začiatok zvýraznenia] Alza.sk[Alza.sk](https://alza.sk/) [Koniec zvýraznenia].[1][2]",
        ]);
        $this->measured('2027-01-04', 1, 'chatgpt', [], [], ['answer' => null, 'status' => 'failed', 'error' => 'Timeout']);

        $this->withSession(['analytics_authed' => true])->getJson('/ai-viditelnost/odpovede?datum=2027-01-04&otazka=1')->assertOk()->assertExactJson([
            ['nastroj' => 'ChatGPT', 'stav' => 'failed', 'chyba' => 'Timeout', 'text' => null, 'znacky' => [], 'zdroje' => []],
            ['nastroj' => 'Google AI Mode', 'stav' => 'done', 'chyba' => null, 'text' => "Tašky\n\n* ŠEVT má výber.\n\n1. Aj Alza.sk.", 'znacky' => ['ŠEVT'],
                'zdroje' => [['url' => 'https://www.sevt.sk/a', 'domena' => 'sevt.sk', 'nas' => false]]],
        ]);
        $this->getJson('/ai-viditelnost/odpovede?datum=x&otazka=1')->assertUnprocessable();
    }

    private function page(string $query = '')
    {
        return $this->withSession(['analytics_authed' => true])->get('/ai-viditelnost'.$query)->assertOk();
    }

    /**
     * @param  list<string>  $brands
     * @param  list<string>  $sources
     * @param  array<string, mixed>  $data
     */
    private function measured(string $date, int $question, string $engine, array $brands, array $sources = [], array $data = []): void
    {
        $position = array_search('Titi Papiernictvo', $brands, true);
        DB::table('titi_ai_answer')->insert([
            'measured_on' => $date, 'question_no' => $question, 'question' => "Otázka {$question}", 'topic' => $question < 3 ? 'Tašky' : 'Predajne',
            'engine' => $engine, 'status' => 'done', 'answer' => 'Odpoveď', 'brands' => json_encode($brands),
            'position' => $position === false ? null : $position + 1,
            'cited' => collect($sources)->contains(fn (string $url): bool => app(AiVisibility::class)->isOwn($url)),
            'sources' => json_encode($sources), 'cost' => 0.0125, 'created_at' => now(), 'updated_at' => now(), ...$data,
        ]);
    }

    /** @param  callable(string): array<string, mixed>  $collected  čo vráti vyzdvihnutie úlohy z frontu */
    private function fakeApi(callable $collected): void
    {
        $engine = fn (string $url): string => match (true) {
            str_contains($url, 'chat_gpt') => 'chatgpt',
            str_contains($url, 'gemini') => 'gemini',
            str_contains($url, 'organic') => 'ai_overviews',
            str_contains($url, 'ai_mode') => 'ai_mode',
        };

        Http::fake(function (Request $request) use ($collected, $engine) {
            $url = $request->url();
            if (str_contains($url, 'perplexity')) {
                return Http::response(['cost' => 0.006, 'tasks' => [$this->task(['items' => [['sections' => [['text' => 'FaxCopy']]]]])]]);
            }
            if (str_ends_with($url, '/task_post')) {
                return Http::response(['tasks' => array_map(fn (array $task): array => [
                    'id' => 'uloha-'.$task['tag'], 'status_code' => 20100, 'status_message' => 'Task Created.', 'cost' => 0.0012, 'data' => ['tag' => $task['tag']],
                ], $request->data())]);
            }

            return Http::response(['cost' => 0.0012, 'tasks' => [$collected($engine($url))]]); // zopakovaná cena z frontu
        });
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function task(array $result): array
    {
        return ['status_code' => 20000, 'status_message' => 'Ok.', 'result' => [$result]];
    }
}
