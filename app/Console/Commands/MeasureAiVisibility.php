<?php

namespace App\Console\Commands;

use App\Services\AiVisibility;
use App\Services\AiVisibilityMeasurement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MeasureAiVisibility extends Command
{
    /** Zámok, aby sa dva behy nespýtali (a nezaplatili) dvakrát. Uvoľní sa aj po páde behu. */
    private const LOCK_SECONDS = 1800;

    protected $signature = 'ai-visibility:measure {--start : Založí dnešné meranie všetkých otázok (platené volania)}';

    protected $description = 'Meranie AI viditeľnosti: pošle čakajúce otázky do DataForSEO a uloží hotové odpovede';

    public function handle(AiVisibility $visibility, AiVisibilityMeasurement $measurement): int
    {
        if (! $visibility->configured()) {
            $this->error('Chýba DATAFORSEO_LOGIN alebo DATAFORSEO_PASSWORD v .env.');

            return self::FAILURE;
        }
        if (! $measurement->ready()) {
            $this->error('Chýba tabuľka '.AiVisibilityMeasurement::TABLE.' – treba spustiť SQL.');

            return self::FAILURE;
        }

        $lock = Cache::lock('ai-visibility', self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->warn('Meranie práve beží v inom procese.');

            return self::SUCCESS;
        }

        try {
            if ($this->option('start')) {
                $measurement->start();
            }
            $this->info('Čaká sa ešte na '.$measurement->advance().' odpovedí.');
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
