<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Meranie AI viditeľnosti: všetky otázky vo všetkých nástrojoch v jeden deň.
 *
 * start() len založí riadky v titi_ai_answer, prácu robí advance(): vyzdvihne hotové odpovede,
 * zaradí nové úlohy do frontu a Perplexity sa opýta naživo. Púšťa sa opakovane, kým niečo čaká
 * (routes/console.php), takže prerušené meranie sa samo dokončí.
 */
class AiVisibilityMeasurement
{
    public const TABLE = 'titi_ai_answer';

    private const ATTEMPTS = 3;

    /** Front má odpovedať do 45 minút. */
    private const GIVE_UP_HOURS = 6;

    /** Koľko úloh prijme DataForSEO v jednom dopyte. */
    private const QUEUE_BATCH = 100;

    /** Po koľkých odpovediach sa ukladá – jedna môže mať stovky kB. */
    private const SAVE_BATCH = 20;

    private const RECOUNT_BATCH = 100;

    /** Prepočítavajú sa len merania, ktoré stránka ukazuje. */
    private const RECOUNT_WEEKS = 13;

    public function __construct(private AiVisibility $visibility, private AiVisibilityQuestions $questions) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public function waiting(): int
    {
        return $this->ready() ? $this->open()->count() : 0;
    }

    /** Založí dnešné meranie. Keď už dnes prebehlo, zopakuje len otázky, ktoré zlyhali. */
    public function start(): void
    {
        $now = now();
        $rows = [];
        foreach ($this->questions->next() as $number => ['group' => $topic, 'question' => $question]) {
            foreach (array_keys(AiVisibility::ENGINES) as $engine) {
                $rows[] = [
                    'measured_on' => $now->toDateString(), 'question_no' => $number, 'question' => $question, 'topic' => $topic,
                    'engine' => $engine, 'status' => 'waiting', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        DB::table(self::TABLE)->insertOrIgnore($rows);
        DB::table(self::TABLE)->where('measured_on', $now->toDateString())->where('status', 'failed')
            ->update(['status' => 'waiting', 'attempts' => 0, 'task_id' => null, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return int koľko odpovedí ešte chýba */
    public function advance(): int
    {
        $this->collect();
        $this->enqueue();
        $this->askLive();

        return $this->waiting();
    }

    /**
     * Znova nájde sledované značky v uložených odpovediach, aby po zmene zoznamu konkurentov sedeli aj staršie merania.
     * Nikoho sa nepýta, takže nič nestojí.
     *
     * @return int koľko odpovedí sa zmenilo
     */
    public function recount(): int
    {
        $changed = 0;
        DB::table(self::TABLE)
            ->where('measured_on', '>=', now()->subWeeks(self::RECOUNT_WEEKS)->toDateString())
            ->whereNotNull('answer')
            ->select('id', 'answer', 'brands')
            ->chunkById(self::RECOUNT_BATCH, function (Collection $rows) use (&$changed): void {
                foreach ($rows as $row) {
                    $mentions = $this->visibility->mentions($row->answer);
                    if ($mentions['brands'] !== json_decode($row->brands ?? '[]', true)) {
                        $this->update($row, [...$mentions, 'brands' => $this->json($mentions['brands'])]);
                        $changed++;
                    }
                }
            });

        return $changed;
    }

    private function collect(): void
    {
        foreach ($this->open()->whereNotNull('task_id')->get()->keyBy('id')->chunk(self::SAVE_BATCH) as $rows) {
            $results = $this->visibility->fetch($rows->map(fn (object $row): array => ['engine' => $row->engine, 'task_id' => $row->task_id])->all());
            foreach ($results as $id => $result) {
                if ($result !== null) {
                    $this->store($rows[$id], $result);
                } elseif ($rows[$id]->created_at < now()->subHours(self::GIVE_UP_HOURS)->toDateTimeString()) {
                    $this->update($rows[$id], ['status' => 'failed', 'error' => 'Odpoveď neprišla do '.self::GIVE_UP_HOURS.' hodín.']);
                }
            }
        }
    }

    private function enqueue(): void
    {
        $byEngine = $this->open()->whereNull('task_id')->get()
            ->filter(fn (object $row): bool => $this->visibility->hasQueue($row->engine))
            ->groupBy('engine');

        foreach ($byEngine as $engine => $engineRows) {
            foreach ($engineRows->keyBy('id')->chunk(self::QUEUE_BATCH) as $rows) {
                foreach ($this->visibility->enqueue($engine, $rows->pluck('question', 'id')->all()) as $id => $task) {
                    $rows[$id]->attempts++;
                    if ($task['error'] !== null) {
                        $this->fail($rows[$id], $task['error']);

                        continue;
                    }
                    $this->update($rows[$id], [
                        'task_id' => $task['task_id'],
                        'attempts' => $rows[$id]->attempts,
                        'cost' => $rows[$id]->cost + $task['cost'],
                    ]);
                }
            }
        }
    }

    private function askLive(): void
    {
        $byEngine = $this->open()->whereNull('task_id')->get()
            ->reject(fn (object $row): bool => $this->visibility->hasQueue($row->engine))
            ->groupBy('engine');

        foreach ($byEngine as $engine => $engineRows) {
            foreach ($engineRows->keyBy('id')->chunk(self::SAVE_BATCH) as $rows) {
                foreach ($this->visibility->askEach($engine, $rows->pluck('question', 'id')->all()) as $id => $result) {
                    $rows[$id]->attempts++;
                    $this->store($rows[$id], $result);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $result */
    private function store(object $row, array $result): void
    {
        if ($result['error'] !== null) {
            $this->fail($row, $result['error']);

            return;
        }

        $this->update($row, [
            'status' => 'done',
            'attempts' => $row->attempts,
            'error' => null,
            'answer' => $result['answer'],
            'brands' => $this->json($result['brands']),
            'position' => $result['position'],
            'cited' => $result['cited'],
            'sources' => $this->json($result['sources']),
            'cost' => $row->cost + $result['cost'],
        ]);
    }

    /** Zlyhanú otázku skúsi najbližší beh znova, po treťom pokuse ju nechá tak. */
    private function fail(object $row, string $error): void
    {
        $this->update($row, [
            'status' => $row->attempts < self::ATTEMPTS ? 'waiting' : 'failed',
            'attempts' => $row->attempts,
            'task_id' => null,
            'error' => Str::limit($error, 250),
        ]);
    }

    /** @param  list<string>  $list */
    private function json(array $list): string
    {
        return json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param  array<string, mixed>  $values */
    private function update(object $row, array $values): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update([...$values, 'updated_at' => now()]);
    }

    private function open(): Builder
    {
        return DB::table(self::TABLE)->where('status', 'waiting');
    }
}
