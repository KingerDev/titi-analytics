<?php

namespace App\Console\Commands;

use App\Services\AiVisibility;
use App\Services\AiVisibilityQuestions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class TryAiVisibility extends Command
{
    /** Z každej skupiny jedna otázka: taška pre prváka, zošit 440, Topgal, čo potrebuje prvák, hodiny v Banskej Bystrici. */
    private const DEFAULT_QUESTIONS = [1, 20, 29, 37, 46];

    protected $signature = 'ai-visibility:try
        {question?* : Čísla otázok z config/ai_visibility.php (variabilná = 1000 + jej ID), bez nich päť vybraných}
        {--engine=* : Len vybrané nástroje: chatgpt, gemini, perplexity, ai_overviews, ai_mode}';

    protected $description = 'Skúška AI viditeľnosti: položí pár otázok AI nástrojom cez DataForSEO a ukáže, či spomenú Titi (platené volania)';

    public function handle(AiVisibility $visibility, AiVisibilityQuestions $visibilityQuestions): int
    {
        if (! $visibility->configured()) {
            $this->error('Chýba DATAFORSEO_LOGIN alebo DATAFORSEO_PASSWORD v .env.');

            return self::FAILURE;
        }

        $questions = $visibilityQuestions->next();
        $numbers = $this->argument('question') ?: self::DEFAULT_QUESTIONS;
        $engines = $this->option('engine') ?: array_keys(AiVisibility::ENGINES);
        $unknown = [
            ...array_diff($numbers, array_keys($questions)),
            ...array_diff($engines, array_keys(AiVisibility::ENGINES)),
        ];
        if ($unknown !== []) {
            $this->error('Neznáma otázka alebo nástroj: '.implode(', ', $unknown));

            return self::FAILURE;
        }

        $saved = [];
        foreach ($numbers as $number) {
            ['group' => $group, 'question' => $question] = $questions[$number];
            $this->newLine();
            $this->info("{$number}. {$question}");
            $results = $visibility->ask($question, $engines);
            $this->table(
                ['Nástroj', 'Titi', 'Spomenuté značky', 'Náš web v zdrojoch', 'Zdrojov', 'Cena $'],
                array_map($this->row(...), $engines, $results)
            );
            $saved[] = ['number' => (int) $number, 'group' => $group, 'question' => $question, 'results' => $results];
        }

        $all = collect($saved)->flatMap(fn (array $row): array => array_values($row['results']));
        $path = 'ai-visibility/'.now()->format('Y-m-d_His').'.json';
        Storage::disk('local')->put($path, json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        $this->newLine();
        $this->line('Spolu: '.number_format($all->sum('cost'), 4).' $');
        $this->line('Celé odpovede: '.Storage::disk('local')->path($path));

        return $all->every(fn (array $result): bool => $result['error'] !== null) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<string|int>
     */
    private function row(string $engine, array $result): array
    {
        $label = AiVisibility::ENGINES[$engine];
        $cost = number_format($result['cost'], 4);

        if ($result['error'] !== null) {
            return [$label, 'chyba', $result['error'], '', '', $cost];
        }
        if ($result['answer'] === null) {
            return [$label, '–', 'AI odpoveď sa nezobrazila', '', '', $cost];
        }

        return [
            $label,
            $result['position'] === null ? 'nie' : $result['position'].'. v poradí',
            implode(', ', $result['brands']) ?: 'žiadna',
            $result['cited'] ? 'áno' : 'nie',
            count($result['sources']),
            $cost,
        ];
    }
}
