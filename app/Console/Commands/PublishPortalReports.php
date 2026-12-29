<?php

namespace App\Console\Commands;

use App\Services\AiReports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Uloží hotové prehľady o AI do titi_ai_report, odkiaľ ich číta modul TITI AI na TSV portáli.
 *
 * Portál sám nič nepočíta. Ide to cez spoločnú databázu a nie cez API, lebo testovací portál
 * sa von zo servera nedostane a ostrý takto funguje aj vtedy, keď analytika práve nebeží.
 */
class PublishPortalReports extends Command
{
    public const TABLE = 'titi_ai_report';

    /** Obdobia, ktoré sa dajú na portáli vybrať (počet dní vrátane dneška). */
    private const PERIODS = [7, 30, 90, 365];

    protected $signature = 'portal:publish';

    protected $description = 'Uloží prehľady o AI pre modul TITI AI na TSV portáli';

    public function handle(AiReports $reports): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            $this->error('Chýba tabuľka '.self::TABLE.' – treba spustiť SQL.');

            return self::FAILURE;
        }

        foreach (self::PERIODS as $days) {
            $from = now()->subDays($days - 1)->startOfDay()->toDateTimeString();
            $to = now()->endOfDay()->toDateTimeString();

            $this->store('prehlad', (string) $days, $reports->overview($from, $to));
            $this->store('predaj', (string) $days, $reports->sales($from, $to));
            $this->store('vyhladavanie', (string) $days, $reports->search($from, $to));
        }

        foreach ($reports->visibility() as $variant => $data) {
            $this->store('viditelnost', $variant, $data);
        }

        $this->info('Prehľady pre portál sú uložené.');

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $data */
    private function store(string $report, string $variant, array $data): void
    {
        DB::table(self::TABLE)->updateOrInsert(
            ['report' => $report, 'variant' => $variant],
            [
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ],
        );
    }
}
