<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Čo AI nástroje odpovedajú na otázky zákazníkov: či spomenú Titi, koho iného a z akých webov čerpajú.
 *
 * Odpovede dodáva DataForSEO. Zmienka značky v texte a náš web medzi zdrojmi sú dve rôzne veci –
 * AI vie Titi odporučiť bez toho, aby náš web čítala.
 */
class AiVisibility
{
    public const ENGINES = [
        'chatgpt' => 'ChatGPT',
        'gemini' => 'Gemini',
        'perplexity' => 'Perplexity',
        'ai_overviews' => 'Google AI Overviews',
        'ai_mode' => 'Google AI Mode',
    ];

    private const BASE_URL = 'https://api.dataforseo.com/v3/';

    private const PATHS = [
        'chatgpt' => 'ai_optimization/chat_gpt/llm_scraper',
        'gemini' => 'ai_optimization/gemini/llm_scraper',
        'perplexity' => 'ai_optimization/perplexity/llm_responses',
        'ai_overviews' => 'serp/google/organic',
        'ai_mode' => 'serp/google/ai_mode',
    ];

    /** Živá odpoveď trvá podľa dokumentácie do 120 sekúnd, AI Overviews s dohľadaním adries zdrojov do 260. */
    private const TIMEOUT = 270;

    private const STATUS_OK = 20000;

    private const STATUS_CREATED = 20100;

    /** Úloha je prijatá alebo čaká vo fronte. */
    private const STATUS_WAITING = [40601, 40602];

    /** Vyhľadávač dočasne neodpovedal – neúčtuje sa a stačí sa spýtať znova. */
    private const STATUS_ENGINE_FAILED = 40101;

    private const ATTEMPTS = 3;

    /** DataForSEO dovolí najviac 30 dopytov naraz. */
    private const CONCURRENCY = 20;

    public function configured(): bool
    {
        return filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password'));
    }

    /** @return array<int, array{group: string, question: string}> otázky očíslované od 1 */
    public function questions(): array
    {
        $numbered = [];
        foreach (config('ai_visibility.questions') as $group => $questions) {
            foreach ($questions as $question) {
                $numbered[count($numbered) + 1] = ['group' => $group, 'question' => $question];
            }
        }

        return $numbered;
    }

    /** Front je lacnejší ako živá odpoveď, Perplexity ho však nemá. */
    public function hasQueue(string $engine): bool
    {
        return $engine !== 'perplexity';
    }

    /**
     * Zaradí otázky pre jeden nástroj do frontu, najviac 100 naraz.
     *
     * @param  array<int, string>  $questions  podľa ID, ktoré sa vráti v odpovedi
     * @return array<int, array{task_id: ?string, error: ?string, cost: float}>
     */
    public function enqueue(string $engine, array $questions): array
    {
        $body = [];
        foreach ($questions as $id => $question) {
            $body[] = [...$this->payload($engine, $question), 'tag' => (string) $id];
        }

        $response = $this->send(['post' => [self::PATHS[$engine].'/task_post', $body]])['post'];
        $tasks = $response instanceof Response ? collect($response->json('tasks'))->keyBy('data.tag') : collect();

        return array_map(function (int $id) use ($tasks, $response): array {
            $task = $tasks->get($id);
            $created = ($task['status_code'] ?? null) === self::STATUS_CREATED;

            return [
                'task_id' => $created ? $task['id'] : null,
                'error' => $created ? null : ($task['status_message'] ?? $this->error($response) ?? 'Úloha sa nevytvorila.'),
                'cost' => $created ? (float) $task['cost'] : 0.0,
            ];
        }, array_combine(array_keys($questions), array_keys($questions)));
    }

    /**
     * Vyzdvihne odpovede z frontu. Kým odpoveď nie je hotová alebo služba neodpovedá, výsledok je null.
     * Platí sa len za zaradenie do frontu, cena sa tu iba zopakuje – preto sa druhýkrát neráta.
     *
     * @param  array<int, array{engine: string, task_id: string}>  $tasks
     * @return array<int, ?array<string, mixed>>
     */
    public function fetch(array $tasks): array
    {
        $responses = $this->send(array_map(
            fn (array $task): array => [self::PATHS[$task['engine']].'/task_get/advanced/'.$task['task_id'], null],
            $tasks
        ));

        $results = [];
        foreach ($tasks as $id => $task) {
            $response = $responses[$id];
            $code = $response instanceof Response ? $response->json('tasks.0.status_code') : null;
            $results[$id] = $code === null || in_array($code, self::STATUS_WAITING, true) ? null : [...$this->result($task['engine'], $response), 'cost' => 0.0];
        }

        return $results;
    }

    /**
     * Živé odpovede jedného nástroja na viac otázok.
     *
     * @param  array<int, string>  $questions
     * @return array<int, array<string, mixed>>
     */
    public function askEach(string $engine, array $questions): array
    {
        $responses = $this->send(array_map(fn (string $question): array => $this->live($engine, $question), $questions));

        return array_map(fn (Response|Throwable $response): array => $this->result($engine, $response), $responses);
    }

    /**
     * Položí otázku všetkým zadaným nástrojom naraz. Chyba jedného nástroja nezhodí ostatné.
     *
     * @param  list<string>  $engines
     * @return array<string, array{error: ?string, answer: ?string, sources: list<string>, brands: list<string>, position: ?int, cited: bool, cost: float, raw: ?array<string, mixed>}>
     */
    public function ask(string $question, array $engines): array
    {
        $results = [];
        $pending = $engines;
        for ($attempt = 1; $pending !== [] && $attempt <= self::ATTEMPTS; $attempt++) {
            $responses = $this->send(array_map(fn (string $engine): array => $this->live($engine, $question), array_combine($pending, $pending)));
            foreach ($pending as $engine) {
                $results[$engine] = $this->result($engine, $responses[$engine]);
            }
            $pending = array_values(array_filter($pending, fn (string $engine): bool => $responses[$engine] instanceof Response
                && $responses[$engine]->json('tasks.0.status_code') === self::STATUS_ENGINE_FAILED));
        }

        return $results;
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} */
    private function live(string $engine, string $question): array
    {
        return [self::PATHS[$engine].($this->hasQueue($engine) ? '/live/advanced' : '/live'), [$this->payload($engine, $question)]];
    }

    /**
     * @param  array<int|string, array{0: string, 1: ?array<int, mixed>}>  $requests  cesta a telo, bez tela ide o GET
     * @return array<int|string, Response|Throwable>
     */
    private function send(array $requests): array
    {
        $responses = [];
        foreach (array_chunk($requests, self::CONCURRENCY, true) as $chunk) {
            $responses += Http::pool(function (Pool $pool) use ($chunk): void {
                foreach ($chunk as $key => [$path, $body]) {
                    $request = $pool->as((string) $key)
                        ->withBasicAuth(config('services.dataforseo.login'), config('services.dataforseo.password'))
                        ->timeout(self::TIMEOUT);
                    $body === null ? $request->get(self::BASE_URL.$path) : $request->post(self::BASE_URL.$path, $body);
                }
            });
        }

        return $responses;
    }

    /** @return array<string, mixed> */
    private function payload(string $engine, string $question): array
    {
        if ($engine === 'perplexity') {
            return [
                'user_prompt' => $question,
                'model_name' => 'sonar',
                'web_search_country_iso_code' => config('ai_visibility.country'),
            ];
        }

        $payload = [
            'keyword' => $question,
            'location_code' => config('ai_visibility.location_code'),
            'language_code' => config('ai_visibility.language_code'),
        ];

        return $engine === 'ai_overviews' ? [...$payload, 'load_async_ai_overview' => true, 'resolve_goto_urls' => true] : $payload;
    }

    /** @return array{error: ?string, answer: ?string, sources: list<string>, brands: list<string>, position: ?int, cited: bool, cost: float, raw: ?array<string, mixed>} */
    private function result(string $engine, Response|Throwable $response): array
    {
        $error = $this->error($response);
        $raw = $error === null ? $response->json('tasks.0.result.0') : null;
        [$answer, $sources] = $raw === null ? [null, []] : $this->extract($engine, $raw);
        $brands = $answer === null ? [] : $this->brands($answer);
        $position = array_search(config('ai_visibility.own_brand'), $brands, true);

        return [
            'error' => $error,
            'answer' => $answer,
            'sources' => $sources,
            'brands' => $brands,
            'position' => $position === false ? null : $position + 1,
            'cited' => collect($sources)->contains(fn (string $url): bool => $this->isOwn($url)),
            'cost' => $response instanceof Response ? (float) $response->json('cost') : 0.0,
            'raw' => $raw,
        ];
    }

    private function error(Response|Throwable $response): ?string
    {
        if ($response instanceof Throwable) {
            return $response->getMessage();
        }

        if ($response->successful() && $response->json('tasks.0.status_code') === self::STATUS_OK) {
            return null;
        }

        return $response->json('tasks.0.status_message') ?? $response->json('status_message') ?? 'HTTP '.$response->status();
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{0: ?string, 1: list<string>} text odpovede (null = nástroj nič nezobrazil) a adresy zdrojov
     */
    private function extract(string $engine, array $raw): array
    {
        if ($engine === 'chatgpt' || $engine === 'gemini') {
            return [$this->text([$raw['markdown'] ?? null]), $this->urls([data_get($raw, 'sources.*.url')])];
        }

        if ($engine === 'perplexity') {
            return [
                $this->text((array) data_get($raw, 'items.*.sections.*.text')),
                $this->urls([data_get($raw, 'items.*.sections.*.annotations.*.url')]),
            ];
        }

        $overview = collect($raw['items'] ?? [])->firstWhere('type', 'ai_overview') ?? [];

        return [
            $this->text([$overview['markdown'] ?? null]),
            $this->urls([data_get($overview, 'references.*.url'), data_get($overview, 'items.*.references.*.url')]),
        ];
    }

    /**
     * Text bez obrázkov – tie bývajú vložené priamo v odpovedi a majú aj stovky kB.
     *
     * @param  array<int, ?string>  $parts
     */
    private function text(array $parts): ?string
    {
        $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', implode("\n\n", array_filter($parts)));

        return trim($text) === '' ? null : trim($text);
    }

    /**
     * @param  array<int, mixed>  $lists
     * @return list<string>
     */
    private function urls(array $lists): array
    {
        return collect($lists)->flatten()->filter()->unique()->values()->all();
    }

    /**
     * Sledované značky v poradí, v akom ich odpoveď prvýkrát spomenie.
     *
     * @return list<string>
     */
    private function brands(string $answer): array
    {
        $text = $this->withoutLinks($answer);
        $offsets = [];
        foreach (config('ai_visibility.brands') as $brand => $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                $offsets[$brand] = $match[0][1];
            }
        }
        asort($offsets);

        return array_keys($offsets);
    }

    /**
     * Adresa v odkaze ani citácia „[sevt.sk](https://sevt.sk/…)“ nie je odporúčanie značky, text odkazu „[ŠEVT](…)“ áno.
     * Google pred číslo zdroja píše jeho názov za neviditeľný znak U+2060: „…učiteľky.⁠Ševt +2[[1]](…)“.
     */
    private function withoutLinks(string $markdown): string
    {
        $text = preg_replace('/\x{2060}[^\[\n]*(?=\[\[\d)/u', ' ', $markdown);
        $text = preg_replace_callback(
            '/\[([^\[\]]*)\]\(([^)]*)\)/u',
            fn (array $link): string => $this->host($link[2]) === preg_replace('/^www\./', '', trim($link[1])) ? ' ' : $link[1],
            $text
        );

        return preg_replace('#https?://\S+#u', ' ', $text);
    }

    /**
     * Odpoveď ako obyčajný text na zobrazenie: bez značiek formátovania, adries a čísel zdrojov.
     * Google opakuje názov pred odkazom („Alza.sk[Alza.sk](…)“), ostane len raz.
     */
    public function readable(string $markdown): string
    {
        return trim(preg_replace(
            [
                '/\x{2060}[^\[\n]*(?=\[\[\d)/u',
                '/\[\[?\d+\]\]?(?:\([^)]*\))?/u',
                '/([^\[\]\n]+)\[\1\]\([^)]*\)/u',
                '/\[([^\[\]]*)\]\([^)]*\)/u',
                '/\[(?:Začiatok|Koniec) zvýraznenia\]/u',
                '/^#+ */mu',
                '/\*\*|`/u',
                '/\\\\([^\w\s])/u',
                '/(?<=\S)[ \t]+(?=[.,;:](?:\s|$))/mu',
                '/(?<=\S)[ \t]{2,}/u',
                "/\n{3,}/",
            ],
            ['', '', '$1', '$1', '', '', '', '$1', '', ' ', "\n\n"],
            $markdown
        ));
    }

    public function isOwn(string $url): bool
    {
        $host = $this->host($url);

        return collect(config('ai_visibility.own_domains'))
            ->contains(fn (string $domain): bool => $host === $domain || str_ends_with($host, '.'.$domain));
    }

    public function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }
}
