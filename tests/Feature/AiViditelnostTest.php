<?php

namespace Tests\Feature;

use App\Services\AiVisibility;
use App\Services\AiVisibilityQuestions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Skúšobný príkaz ai-visibility:try: čo pošle do DataForSEO a ako z odpovedí určí zmienky značiek a zdroje.
 */
class AiViditelnostTest extends TestCase
{
    private const API = 'api.dataforseo.com/v3/';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dataforseo', ['login' => 'skuska', 'password' => 'tajne']);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_without_credentials_it_asks_nobody(): void
    {
        config()->set('services.dataforseo.password', null);
        Http::fake();

        $this->artisan('ai-visibility:try')->expectsOutputToContain('Chýba DATAFORSEO_LOGIN')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_unknown_question_or_engine_asks_nobody(): void
    {
        Http::fake();

        $this->artisan('ai-visibility:try', ['question' => [2]])->expectsOutputToContain('Neznáma otázka alebo nástroj: 2')->assertFailed();
        $this->artisan('ai-visibility:try', ['--engine' => ['copilot']])->expectsOutputToContain('copilot')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_it_asks_all_engines_in_slovak_and_saves_what_they_said(): void
    {
        Http::fake([
            self::API.'ai_optimization/chat_gpt/*' => $this->answer([
                'markdown' => 'Skús [ŠEVT](https://www.sevt.sk/tasky) alebo Titi Papiernictvo, prípadne preskoly.sk.',
                'sources' => [['url' => 'https://www.sevt.sk/tasky'], ['url' => 'https://www.titi.shopweb.sk/produkty/pisanie?utm_source=chatgpt.com']],
            ]),
            self::API.'ai_optimization/gemini/*' => $this->answer(['markdown' => 'Odporúčam TITI.', 'sources' => null]),
            self::API.'ai_optimization/perplexity/*' => $this->answer(['items' => [['type' => 'message', 'sections' => [
                ['type' => 'text', 'text' => 'Najlepší je FaxCopy.', 'annotations' => [['url' => 'https://www.faxcopy.sk/a'], ['url' => 'https://www.faxcopy.sk/a']]],
            ]]]]),
            self::API.'serp/google/organic/*' => $this->answer(['items' => [['type' => 'organic', 'url' => 'https://titi.shopweb.sk/']]]),
            self::API.'serp/google/ai_mode/*' => $this->answer(['items' => [[
                'type' => 'ai_overview',
                'markdown' => 'Junior papier.',
                'references' => null,
                'items' => [['references' => [['url' => 'https://www.juniorpapier.sk/x']]], ['references' => null]],
            ]]]),
        ]);

        $this->artisan('ai-visibility:try', ['question' => [1]])
            ->expectsOutputToContain('Kde kúpim školskú tašku pre prváka?')
            ->expectsOutputToContain('Spolu: 0.0200 $')
            ->assertSuccessful();

        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('skuska:tajne'))
            && str_contains($request->url(), 'chat_gpt')
            && $request->data() === [['keyword' => 'Kde kúpim školskú tašku pre prváka?', 'location_code' => 2703, 'language_code' => 'sk']]);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'perplexity')
            && $request->data() === [['user_prompt' => 'Kde kúpim školskú tašku pre prváka?', 'model_name' => 'sonar', 'web_search_country_iso_code' => 'SK']]);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'organic')
            && $request->data()[0]['load_async_ai_overview'] === true
            && $request->data()[0]['resolve_goto_urls'] === true);

        $files = Storage::disk('local')->files('ai-visibility');
        $this->assertCount(1, $files);
        $results = json_decode(Storage::disk('local')->get($files[0]), true)[0]['results'];

        $this->assertSame(['ŠEVT', 'Titi Papiernictvo', 'Preskoly'], $results['chatgpt']['brands']);
        $this->assertSame(2, $results['chatgpt']['position']);
        $this->assertTrue($results['chatgpt']['cited']);
        $this->assertSame(1, $results['gemini']['position']);
        $this->assertFalse($results['gemini']['cited']);
        $this->assertSame(['FaxCopy'], $results['perplexity']['brands']);
        $this->assertSame(['https://www.faxcopy.sk/a'], $results['perplexity']['sources']);
        $this->assertNull($results['perplexity']['position']);
        $this->assertNull($results['ai_overviews']['answer']);
        $this->assertNull($results['ai_overviews']['error']);
        $this->assertSame(['https://www.juniorpapier.sk/x'], $results['ai_mode']['sources']);
    }

    public function test_common_words_citations_and_addresses_are_not_brand_mentions(): void
    {
        $brands = fn (string $markdown): array => $this->askChatGpt($this->answer(['markdown' => $markdown]))['brands'];

        $this->assertSame([], $brands('Školské tašky a potreby pre školy kúpite v papiernictve.'));
        $this->assertSame([], $brands('Aktovka má mať do 1 kg.[www.sevt.sk](https://www.sevt.sk/blog)[[1]](https://www.preskoly.sk/a)'));
        $this->assertSame([], $brands('![Titi](https://titi.shopweb.sk/logo.png) Pozrite https://titi.shopweb.sk/home'));
        $this->assertSame([], $brands('Kvantita a identita, petiti, titino.'));
        $this->assertSame([], $brands("Zoznam dá učiteľka.\u{2060}Ševt +2[[1]](https://www.sevt.sk/blog)"));
        $this->assertSame(['ŠEVT', 'Preskoly'], $brands('V ŠEVTe alebo na [PreŠkoly.sk](https://www.preskoly.sk/).'));
        $this->assertSame(['Školské tašky', 'Titi Papiernictvo'], $brands('Obchody skolske-tasky.sk a titi.shopweb.sk'));
        $this->assertSame(['Alza', 'MIRAoffice'], $brands('Na Alze, cez AlzaBox alebo na miraoffice.sk'));
        $this->assertSame([], $brands('Vyzdvihnutie v AlzaBoxe, dizajn Balzac.'));
    }

    public function test_an_error_of_one_engine_does_not_stop_the_others(): void
    {
        Http::fake([
            self::API.'ai_optimization/chat_gpt/*' => Http::response(['status_code' => 40200, 'status_message' => 'Payment Required.'], 402),
            self::API.'ai_optimization/gemini/*' => Http::response(['status_code' => 20000, 'cost' => 0, 'tasks' => [
                ['status_code' => 40501, 'status_message' => "Invalid Field: 'language_code'.", 'result' => null],
            ]]),
            self::API.'ai_optimization/perplexity/*' => Http::failedConnection('Timeout'),
            self::API.'serp/google/ai_mode/*' => $this->answer(['items' => [['type' => 'ai_overview', 'markdown' => 'Titi']]]),
        ]);

        $results = app(AiVisibility::class)->ask('Otázka', ['chatgpt', 'gemini', 'perplexity', 'ai_mode']);

        $this->assertSame('Payment Required.', $results['chatgpt']['error']);
        $this->assertSame("Invalid Field: 'language_code'.", $results['gemini']['error']);
        $this->assertStringContainsString('Timeout', $results['perplexity']['error']);
        $this->assertNull($results['ai_mode']['error']);
        $this->assertSame(1, $results['ai_mode']['position']);

        $this->artisan('ai-visibility:try', ['question' => [1], '--engine' => ['chatgpt']])
            ->expectsOutputToContain('Payment Required.')
            ->assertFailed();
    }

    public function test_it_asks_again_when_the_engine_failed_temporarily(): void
    {
        $failed = Http::response(['status_code' => 20000, 'cost' => 0, 'tasks' => [
            ['status_code' => 40101, 'status_message' => 'Internal SE Server Error.', 'result' => null],
        ]]);
        Http::fake([
            self::API.'serp/google/organic/*' => Http::sequence([$failed, $this->answer(['items' => [['type' => 'ai_overview', 'markdown' => 'Titi']]])]),
            self::API.'serp/google/ai_mode/*' => $failed,
            self::API.'ai_optimization/gemini/*' => $this->answer(['markdown' => 'Titi']),
        ]);

        $results = app(AiVisibility::class)->ask('Otázka', ['ai_overviews', 'ai_mode', 'gemini']);

        $this->assertSame(['ai_overviews', 'ai_mode', 'gemini'], array_keys($results));
        $this->assertSame(1, $results['ai_overviews']['position']);
        $this->assertSame('Internal SE Server Error.', $results['ai_mode']['error']);
        Http::assertSentCount(2 + 3 + 1);
    }

    public function test_questions_are_unique_and_do_not_name_our_shop(): void
    {
        $stable = app(AiVisibilityQuestions::class)->stable();
        $questions = array_column($stable, 'question');
        $retired = [2, 14, 15, 19, 24, 28, 31, 35, 38, 40, 42, 43, 45, 47, 49, 51];

        $this->assertCount(45, $questions);
        $this->assertSame(45, collect(config('ai_visibility.questions'))->flatten()->count()); // žiadne číslo nie je dvakrát
        $this->assertCount(45, array_unique($questions));
        $this->assertSame([], preg_grep('/titi/iu', $questions));
        $this->assertSame([], array_intersect($retired, array_keys($stable)));
        // čísla patria k otázkam z prvého merania 28. 12. 2026
        $this->assertSame('Kde kúpim aktovku Topgal na Slovensku?', $stable[29]['question']);
        $this->assertSame('Kde kúpim školské potreby v Prešove?', $stable[50]['question']);
    }

    /** @return array<string, mixed> */
    private function askChatGpt(mixed $response): array
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([self::API.'*' => $response]);

        return app(AiVisibility::class)->ask('Otázka', ['chatgpt'])['chatgpt'];
    }

    /** @param  array<string, mixed>  $result */
    private function answer(array $result): mixed
    {
        return Http::response(['status_code' => 20000, 'cost' => 0.004, 'tasks' => [
            ['status_code' => 20000, 'status_message' => 'Ok.', 'result' => [$result]],
        ]]);
    }
}
