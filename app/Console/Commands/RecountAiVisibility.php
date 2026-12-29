<?php

namespace App\Console\Commands;

use App\Services\AiVisibilityMeasurement;
use Illuminate\Console\Command;

class RecountAiVisibility extends Command
{
    protected $signature = 'ai-visibility:recount';

    protected $description = 'Prepočíta zmienky značiek v uložených AI odpovediach podľa config/ai_visibility.php (nič neplatí)';

    public function handle(AiVisibilityMeasurement $measurement): int
    {
        if (! $measurement->ready()) {
            $this->error('Chýba tabuľka '.AiVisibilityMeasurement::TABLE.' – treba spustiť SQL.');

            return self::FAILURE;
        }

        $this->info('Zmenených odpovedí: '.$measurement->recount().'.');

        return self::SUCCESS;
    }
}
