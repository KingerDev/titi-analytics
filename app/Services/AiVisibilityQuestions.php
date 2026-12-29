<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Na čo sa AI nástrojov pýtame. Stále otázky sú v config/ai_visibility.php a ráta sa z nich vývoj po týždňoch.
 * Variabilné si píšeme sami na stránke AI viditeľnosť, keď chceme niečo zistiť, a do hlavných čísel nevstupujú.
 */
class AiVisibilityQuestions
{
    public const TABLE = 'titi_ai_question';

    /** Číslo variabilnej otázky v odpovediach je toto plus jej ID, aby sa nestretlo s číslami stálych. */
    private const VARIABLE_OFFSET = 1000;

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** @return array<int, array{group: string, question: string}> podľa trvalého čísla otázky */
    public function stable(): array
    {
        $numbered = [];
        foreach (config('ai_visibility.questions') as $group => $questions) {
            foreach ($questions as $number => $question) {
                $numbered[$number] = ['group' => $group, 'question' => $question];
            }
        }

        return $numbered;
    }

    /** @return array<int, array{group: string, question: string}> otázky najbližšieho merania */
    public function next(): array
    {
        return $this->stable() + $this->variable()->where('active', true)
            ->mapWithKeys(fn (object $row): array => [self::VARIABLE_OFFSET + $row->id => ['group' => $row->topic, 'question' => $row->question]])
            ->all();
    }

    public function isVariable(int $number): bool
    {
        return $number > self::VARIABLE_OFFSET;
    }

    /** @return Collection<int, object{id: int, question: string, topic: string, active: bool, measured: bool}> */
    public function variable(): Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        $measured = $this->measured();

        return DB::table(self::TABLE)->orderBy('id')->get(['id', 'question', 'topic', 'active'])
            ->each(function (object $row) use ($measured): void {
                $row->active = (bool) $row->active;
                $row->measured = in_array(self::VARIABLE_OFFSET + $row->id, $measured);
            });
    }

    public function full(): bool
    {
        return $this->variable()->where('active', true)->count() >= config('ai_visibility.variable_limit');
    }

    public function add(string $question, string $topic): void
    {
        DB::table(self::TABLE)->insert([
            'question' => $question, 'topic' => $topic, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setActive(int $id, bool $active): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['active' => $active, 'updated_at' => now()]);
    }

    /** Otázka, ktorá sa už merala, sa len vypne, aby jej odpovede ostali dohľadateľné. */
    public function remove(int $id): void
    {
        in_array(self::VARIABLE_OFFSET + $id, $this->measured())
            ? $this->setActive($id, false)
            : DB::table(self::TABLE)->where('id', $id)->delete();
    }

    /** @return list<int> čísla variabilných otázok, ktoré už majú odpovede */
    private function measured(): array
    {
        return Schema::hasTable(AiVisibilityMeasurement::TABLE)
            ? DB::table(AiVisibilityMeasurement::TABLE)->where('question_no', '>', self::VARIABLE_OFFSET)->distinct()->pluck('question_no')->all()
            : [];
    }
}
