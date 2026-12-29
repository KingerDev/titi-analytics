<?php

namespace App\Services;

/**
 * Hotové prehľady o AI: z týchto výpočtov číta analytika aj modul TITI AI na TSV portáli
 * (príkaz portal:publish), aby na oboch miestach boli rovnaké čísla.
 */
class AiReports
{
    private const MONTHS = 6;

    /** Koľko posledných meraní viditeľnosti sa dá na portáli otvoriť. */
    private const MEASUREMENTS = 12;

    public function __construct(
        private AiSales $sales,
        private AiJourneys $journeys,
        private AiCrawlers $crawlers,
        private AiSearch $search,
        private AiVisibilityMeasurement $measurement,
        private AiVisibilityReport $visibilityReport,
        private AiVisibilityQuestions $questions,
    ) {}

    /**
     * Čo stojí a zarobí AI v e-shope a koľko ľudí prišlo z ChatGPT, Gemini a ďalších.
     *
     * @return array<string, mixed>
     */
    public function overview(string $from, string $to): array
    {
        $rate = (float) config('analytics.usd_eur');
        $profitability = new AiProfitability($rate);
        $since = $this->trackingSince();

        return [
            'usdEur' => $rate,
            ...$profitability->summary($from, $to),
            'mesiace' => $profitability->months($to),
            'meranieOd' => $since,
            'zdroj' => $since ? $this->sales->aiTotals(max($from, $since), $to) : null,
        ];
    }

    /**
     * Predaj ľuďom, ktorí prišli z AI, a čo AI roboty z e-shopu čítajú.
     *
     * @return array<string, mixed>
     */
    public function sales(string $from, string $to): array
    {
        $since = $this->trackingSince();
        // Objednávky spred merania zdroj nemajú a podiel AI by umelo znížili.
        $start = max($from, (string) $since);

        return [
            'ready' => $this->sales->ready(),
            'meranieOd' => $since,
            'predaj' => $since ? $this->sales->report($start, $to) : null,
            'cesty' => $since ? $this->journeys->report($start, $to) : null,
            'mesiace' => $since ? $this->sales->months(max($this->monthsFrom($to), $since), $to) : [],
            'crawlery' => $this->crawlers->report($from, $to),
        ];
    }

    /** @return array<string, mixed> */
    public function search(string $from, string $to): array
    {
        return $this->search->report($from, $to);
    }

    /**
     * Vývoj viditeľnosti pod kľúčom „vyvoj“ a každé meranie pod svojím dňom.
     *
     * @return array<string, array<string, mixed>>
     */
    public function visibility(): array
    {
        $dates = $this->measurement->ready() ? $this->visibilityReport->measurements() : [];
        $reports = ['vyvoj' => [
            'merania' => array_slice($dates, 0, self::MEASUREMENTS),
            'tyzdne' => $dates === [] ? [] : $this->visibilityReport->weeks($dates),
            'nastroje' => AiVisibility::ENGINES,
            'stale' => array_column($this->questions->stable(), 'question'),
            'limit' => config('ai_visibility.variable_limit'),
            'nase_domeny' => config('ai_visibility.own_domains'),
        ]];

        foreach (array_slice($dates, 0, self::MEASUREMENTS) as $i => $date) {
            $reports[$date] = $this->visibilityReport->report($date, $dates[$i + 1] ?? null);
        }

        return $reports;
    }

    private function trackingSince(): ?string
    {
        return $this->sales->ready() ? $this->sales->trackingSince() : null;
    }

    private function monthsFrom(string $to): string
    {
        return date('Y-m-01 00:00:00', strtotime(substr($to, 0, 7).'-01 -'.(self::MONTHS - 1).' months'));
    }
}
