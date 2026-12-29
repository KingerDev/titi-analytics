<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prehľady z meraní AI viditeľnosti (titi_ai_answer).
 *
 * Podiel sa ráta z odpovedí, ktoré AI naozaj dala: chyby, čakajúce a nezobrazené (Google AI Overviews
 * sa neukážu vždy) sa nepočítajú, inak by výpadok nástroja vyzeral ako horšia viditeľnosť.
 *
 * Hlavné čísla a vývoj sú len zo stálych otázok. Variabilné sa menia podľa toho, čo práve zisťujeme,
 * a s nimi by sa podiel hýbal aj vtedy, keď sa viditeľnosť nezmenila.
 */
class AiVisibilityReport
{
    private const WEEKS = 12;

    private const TOP_LIMIT = 25;

    /** Tržby z AI sa porovnávajú za celé dni pred meraním, deň merania ešte nie je celý. */
    private const SALES_DAYS = 7;

    public function __construct(private AiVisibility $visibility, private AiVisibilityQuestions $questions, private AiSales $sales) {}

    /** @return list<string> dni meraní od najnovšieho */
    public function measurements(): array
    {
        return DB::table(AiVisibilityMeasurement::TABLE)->distinct()->orderByDesc('measured_on')->pluck('measured_on')->all();
    }

    /** @return array<string, mixed> */
    public function report(string $date, ?string $previousDate): array
    {
        $all = $this->rows([$date]);
        $rows = $this->stable($all);
        $previous = $previousDate === null ? collect() : $this->stable($this->rows([$previousDate]));
        $shared = $rows->pluck('question_no')->intersect($previous->pluck('question_no'))->unique();
        $sameQuestions = $rows->whereIn('question_no', $shared);
        $previous = $previous->whereIn('question_no', $shared);

        return [
            'suhrn' => $this->overview($rows, $all),
            'predtym' => $previous->isEmpty() ? null : $this->summary($previous),
            'rovnake' => $previous->isEmpty() || $sameQuestions->count() === $rows->count() ? null : $this->summary($sameQuestions),
            'cena_otazky' => $all->sum('cost') / $all->unique('question_no')->count(),
            'nastroje' => collect(AiVisibility::ENGINES)->map(fn (string $label, string $engine): array => [
                'key' => $engine,
                'label' => $label,
                'konkurent' => $this->topRival($rows->where('engine', $engine)),
                ...$this->summary($rows->where('engine', $engine)),
            ])->values()->all(),
            'skupiny' => $rows->groupBy('topic')->map(fn (Collection $group, string $topic): array => [
                'key' => $topic,
                'konkurent' => $this->topRival($group),
                ...$this->summary($group),
            ])->values()->all(),
            'znacky' => $this->brands($rows, $previous),
            'zdroje' => $this->sources($rows),
            'stranky' => $this->ownPages($rows),
            'otazky' => $this->questions($rows),
            'ostatne' => $this->questions($all->diffKeys($rows)),
        ];
    }

    /**
     * Posledné merania od najnovšieho, vedľa nich návštevy a tržba z AI za 7 dní pred meraním.
     *
     * @param  list<string>  $dates
     * @return list<array<string, mixed>>
     */
    public function weeks(array $dates): array
    {
        $dates = array_slice($dates, 0, self::WEEKS);
        $rows = $this->rows($dates)->groupBy('measured_on');
        $since = $this->sales->ready() ? $this->sales->trackingSince() : null;

        return array_map(function (string $date) use ($rows, $since): array {
            $from = date('Y-m-d 00:00:00', strtotime($date.' -'.self::SALES_DAYS.' days'));
            $to = date('Y-m-d 23:59:59', strtotime($date.' -1 day'));

            return [
                'datum' => $date,
                'konkurent' => $this->topRival($this->stable($rows[$date])),
                ...$this->overview($this->stable($rows[$date]), $rows[$date]),
                ...($since !== null && $since <= $to
                    ? $this->sales->aiTotals($from, $to)
                    : ['ai_navstev' => null, 'ai_objednavok' => null, 'ai_trzba' => null]),
            ];
        }, $dates);
    }

    /** @return list<array<string, mixed>> celé odpovede všetkých nástrojov na jednu otázku */
    public function answers(string $date, int $question): array
    {
        $rows = DB::table(AiVisibilityMeasurement::TABLE)->where('measured_on', $date)->where('question_no', $question)->get()->keyBy('engine');

        return collect(AiVisibility::ENGINES)
            ->filter(fn (string $label, string $engine): bool => $rows->has($engine))
            ->map(fn (string $label, string $engine): array => [
                'nastroj' => $label,
                'stav' => $rows[$engine]->status,
                'chyba' => $rows[$engine]->status === 'failed' ? $rows[$engine]->error : null,
                'text' => $rows[$engine]->answer === null ? null : $this->visibility->readable($rows[$engine]->answer),
                'znacky' => json_decode($rows[$engine]->brands ?? '[]', true),
                'zdroje' => array_map(fn (string $url): array => [
                    'url' => $url,
                    'domena' => $this->visibility->host($url),
                    'nas' => $this->visibility->isOwn($url),
                ], json_decode($rows[$engine]->sources ?? '[]', true)),
            ])->values()->all();
    }

    /**
     * @param  list<string>  $dates
     * @return Collection<int, object>
     */
    private function rows(array $dates): Collection
    {
        return DB::table(AiVisibilityMeasurement::TABLE)
            ->whereIn('measured_on', $dates)
            ->orderBy('question_no')
            ->selectRaw('measured_on, question_no, question, topic, engine, status, brands, position, cited, sources, cost, CASE WHEN answer IS NULL THEN 0 ELSE 1 END as answered')
            ->get()
            ->each(function (object $row): void {
                $row->question_no = (int) $row->question_no;
                $row->answered = (bool) $row->answered;
                $row->cited = (bool) $row->cited;
                $row->brands = json_decode($row->brands ?? '[]', true);
                $row->sources = json_decode($row->sources ?? '[]', true);
            });
    }

    /** Riadky stálych otázok v poradí, v akom sú v configu. */
    private function stable(Collection $rows): Collection
    {
        $order = array_flip(array_keys($this->questions->stable()));

        return $rows->filter(fn (object $row): bool => isset($order[$row->question_no]))
            ->sortBy(fn (object $row): int => $order[$row->question_no]);
    }

    /**
     * Súhrn stálych otázok, ale čakajúce odpovede a cena sú za celé meranie.
     *
     * @return array<string, mixed>
     */
    private function overview(Collection $stable, Collection $all): array
    {
        return [...$this->summary($stable), 'caka' => $all->where('status', 'waiting')->count(), 'cena' => round($all->sum('cost'), 2)];
    }

    /** @return array<string, mixed> */
    private function summary(Collection $rows): array
    {
        $answered = $rows->where('answered', true);
        $mentioned = $answered->whereNotNull('position');

        return [
            'otazok' => $rows->unique('question_no')->count(),
            'otazok_titi' => $mentioned->unique('question_no')->count(),
            'odpovedi' => $answered->count(),
            'zmienok' => $mentioned->count(),
            'podiel' => $this->percent($mentioned->count(), $answered->count()),
            'poradie' => $mentioned->isEmpty() ? null : round($mentioned->avg('position'), 1),
            'citovane' => $answered->where('cited', true)->count(),
            'nezobrazene' => $rows->where('status', 'done')->where('answered', false)->count(),
            'caka' => $rows->where('status', 'waiting')->count(),
            'chyb' => $rows->where('status', 'failed')->count(),
            'cena' => round($rows->sum('cost'), 2),
        ];
    }

    /** @return ?array{nazov: string, zmienok: int} */
    private function topRival(Collection $rows): ?array
    {
        $counts = $rows->pluck('brands')->flatten()->reject(config('ai_visibility.own_brand'))->countBy()->sortDesc();

        return $counts->isEmpty() ? null : ['nazov' => $counts->keys()->first(), 'zmienok' => $counts->first()];
    }

    /** @return list<array<string, mixed>> */
    private function brands(Collection $rows, Collection $previous): array
    {
        $before = $previous->pluck('brands')->flatten()->countBy();
        $all = $rows->pluck('brands')->flatten()->countBy();

        return collect(config('ai_visibility.brands'))->keys()
            ->map(function (string $brand) use ($rows, $before, $all): array {
                $positions = $rows->filter(fn (object $row): bool => in_array($brand, $row->brands, true))
                    ->map(fn (object $row): int => array_search($brand, $row->brands, true) + 1);

                return [
                    'key' => $brand,
                    'zmienok' => $positions->count(),
                    'podiel' => $this->percent($positions->count(), $all->sum()),
                    'podiel_predtym' => $this->percent($before->get($brand, 0), $before->sum()),
                    'poradie' => $positions->isEmpty() ? null : round($positions->avg(), 1),
                ];
            })
            ->sortByDesc('zmienok')->values()->all();
    }

    /** @return list<array{key: string, odpovedi: int, nas: bool}> v koľkých odpovediach AI čerpala z webu */
    private function sources(Collection $rows): array
    {
        return $rows->flatMap(fn (object $row): array => array_unique(array_map($this->visibility->host(...), $row->sources)))
            ->filter()->countBy()->sortDesc()->take(self::TOP_LIMIT)
            ->map(fn (int $count, string $host): array => ['key' => $host, 'odpovedi' => $count, 'nas' => $this->visibility->isOwn('https://'.$host)])
            ->values()->all();
    }

    /** @return list<array{path: string, odpovedi: int, nastroje: list<string>}> naše stránky, z ktorých AI čerpala */
    private function ownPages(Collection $rows): array
    {
        return $rows->flatMap(fn (object $row): array => collect($row->sources)
            ->filter(fn (string $url): bool => $this->visibility->isOwn($url))
            ->map(fn (string $url): string => rawurldecode(parse_url($url, PHP_URL_PATH) ?: '/'))
            ->unique()
            ->map(fn (string $path): array => ['path' => $path, 'nastroj' => AiVisibility::ENGINES[$row->engine] ?? $row->engine])
            ->all())
            ->groupBy('path')
            ->map(fn (Collection $group, string $path): array => [
                'path' => $path,
                'odpovedi' => $group->count(),
                'nastroje' => $group->pluck('nastroj')->unique()->values()->all(),
            ])
            ->sortByDesc('odpovedi')->take(self::TOP_LIMIT)->values()->all();
    }

    /** @return list<array<string, mixed>> otázka a pri každom nástroji, či spomenul Titi */
    private function questions(Collection $rows): array
    {
        return $rows->groupBy('question_no')->map(fn (Collection $group, int $number): array => [
            'cislo' => $number,
            'otazka' => $group->first()->question,
            'skupina' => $group->first()->topic,
            'variabilna' => $this->questions->isVariable($number),
            'nastroje' => $group->keyBy('engine')->map(fn (object $row): array => [
                'stav' => $row->status === 'done' && ! $row->answered ? 'empty' : $row->status,
                'poradie' => $row->position,
                'znacky' => $row->brands,
                'nas_web' => $row->cited,
            ])->all(),
        ])->values()->all();
    }

    private function percent(float|int $part, float|int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }
}
