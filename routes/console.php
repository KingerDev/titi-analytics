<?php

use App\Console\Commands\PublishPortalReports;
use App\Services\AiVisibilityMeasurement;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kontrola nových objednávok a registrácií — každú minútu
Schedule::command('notify:new-activity')->everyMinute();

// AI viditeľnosť — v pondelok nad ránom založí meranie, potom každých 5 minút zbiera odpovede, kým nejaké chýbajú.
// Každú noc prepočíta zmienky v uložených odpovediach, aby po zmene sledovaných značiek sedeli aj staršie merania.
Schedule::command('ai-visibility:recount')->dailyAt('01:30');
Schedule::command('ai-visibility:measure --start')->weeklyOn(1, '02:00');
Schedule::command('ai-visibility:measure')->everyFiveMinutes()->runInBackground()
    ->when(fn (): bool => app(AiVisibilityMeasurement::class)->waiting() > 0);

// Modul TITI AI na TSV portáli — každú hodinu mu uloží čerstvé prehľady
Schedule::command('portal:publish')->hourlyAt(10)->withoutOverlapping()->runInBackground()
    ->when(fn (): bool => Schema::hasTable(PublishPortalReports::TABLE));
