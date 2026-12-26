<?php

use App\Services\AiVisibilityMeasurement;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kontrola nových objednávok a registrácií — každú minútu
Schedule::command('notify:new-activity')->everyMinute();

// AI viditeľnosť — v pondelok nad ránom založí meranie, potom každých 5 minút zbiera odpovede, kým nejaké chýbajú
Schedule::command('ai-visibility:measure --start')->weeklyOn(1, '02:00');
Schedule::command('ai-visibility:measure')->everyFiveMinutes()->runInBackground()
    ->when(fn (): bool => app(AiVisibilityMeasurement::class)->waiting() > 0);
