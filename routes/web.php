<?php

use App\Http\Controllers\AiPredajController;
use App\Http\Controllers\AiRentabilitaController;
use App\Http\Controllers\AiViditelnostController;
use App\Http\Controllers\AiVyhladavanieController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LlmVisitsController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ObjednavkyController;
use App\Http\Controllers\ProduktController;
use App\Http\Controllers\RegistracieController;
use App\Http\Controllers\SeoKontrolaController;
use App\Http\Controllers\SprievodcaController;
use App\Http\Controllers\VyhladavanieController;
use App\Http\Controllers\ZakaznikController;
use Illuminate\Support\Facades\Route;

// Auth routes (verejné)
Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.post');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Analytika (chránené)
Route::middleware('analytics.auth')->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'));
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/registracie', [RegistracieController::class, 'index'])->name('registracie');

    Route::get('/objednavky', [ObjednavkyController::class, 'index'])->name('objednavky');
    Route::get('/objednavky/{id}', [ObjednavkyController::class, 'show'])->name('objednavky.show');

    Route::get('/produkty', [ProduktController::class, 'index'])->name('produkty');
    Route::get('/produkty/{id}', [ProduktController::class, 'show'])->name('produkty.show');

    Route::get('/zakaznici', [ZakaznikController::class, 'index'])->name('zakaznici');
    Route::get('/zakaznici/{id}', [ZakaznikController::class, 'show'])->name('zakaznici.show');
    Route::post('/zakaznici/{id}/prehodit-meno', [ZakaznikController::class, 'swapName'])
        ->whereNumber('id')
        ->name('zakaznici.swap-name');

    Route::get('/ai-predaj', [AiPredajController::class, 'index'])->name('ai-predaj');
    Route::get('/ai-viditelnost', [AiViditelnostController::class, 'index'])->name('ai-viditelnost');
    Route::get('/ai-viditelnost/odpovede', [AiViditelnostController::class, 'odpovede'])->name('ai-viditelnost.odpovede');
    Route::post('/ai-viditelnost/otazky', [AiViditelnostController::class, 'pridatOtazku'])->name('ai-viditelnost.otazky.store');
    Route::post('/ai-viditelnost/otazky/{id}/zapnut', [AiViditelnostController::class, 'zapnutOtazku'])->name('ai-viditelnost.otazky.zapnut')->whereNumber('id');
    Route::delete('/ai-viditelnost/otazky/{id}', [AiViditelnostController::class, 'vypnutOtazku'])->name('ai-viditelnost.otazky.destroy')->whereNumber('id');

    Route::get('/llm-navstevy', [LlmVisitsController::class, 'index'])->name('llm-visits');

    Route::get('/vyhladavanie', [VyhladavanieController::class, 'index'])->name('vyhladavanie');
    Route::get('/vyhladavanie/ai', [AiVyhladavanieController::class, 'index'])->name('vyhladavanie.ai');
    Route::get('/vyhladavanie/sprievodca', [SprievodcaController::class, 'index'])->name('vyhladavanie.sprievodca');

    Route::get('/ai-naklady', [AiRentabilitaController::class, 'index'])->name('ai-naklady');
    Route::post('/ai-naklady/fixne', [AiRentabilitaController::class, 'storeFixedCost'])->name('ai-naklady.fixne.store');
    Route::delete('/ai-naklady/fixne/{id}', [AiRentabilitaController::class, 'destroyFixedCost'])->name('ai-naklady.fixne.destroy')->whereNumber('id');
    Route::post('/ai-naklady/faktura', [AiRentabilitaController::class, 'storeInvoice'])->name('ai-naklady.faktura.store');
    Route::get('/vyhladavanie/live', [VyhladavanieController::class, 'live'])->name('vyhladavanie.live');
    Route::get('/vyhladavanie/{id}/porovnanie', [VyhladavanieController::class, 'porovnanie'])
        ->whereNumber('id')
        ->name('vyhladavanie.porovnanie');

    Route::get('/seo-kontrola', [SeoKontrolaController::class, 'index'])->name('seo-kontrola');
    Route::post('/seo-kontrola', [SeoKontrolaController::class, 'run'])->name('seo-kontrola.run');

    // Polling endpoint pre in-app notifikácie
    Route::get('/notifications/poll', [NotificationController::class, 'poll'])->name('notifications.poll');
});
