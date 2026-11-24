<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stránka AI – náklady a výnosy:
 * - titi_ai_fixed_cost: mesačné fixné náklady AI (Pinecone, Redis, server agenta…) platné
 *   od mesiaca do mesiaca (do = null → stále); na obdobie sa rozpočítajú podľa dní
 * - titi_ai_openai_invoice: suma z faktúry OpenAI za mesiac – porovná sa so zapísanými
 *   nákladmi (rozdiel = zmena cenníka alebo volania, ktoré sa nezapisujú)
 *
 * Pozn.: produkčná DB sa nespravuje cez artisan migrate – SQL treba spustiť ručne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('titi_ai_fixed_cost', function (Blueprint $table) {
            $table->id();
            $table->string('polozka', 60);
            $table->decimal('suma', 10, 2);   // za mesiac
            $table->char('mena', 3)->default('EUR'); // EUR | USD
            $table->char('od', 7);             // RRRR-MM
            $table->char('do', 7)->nullable(); // RRRR-MM vrátane, null = stále
            $table->timestamps();
        });

        Schema::create('titi_ai_openai_invoice', function (Blueprint $table) {
            $table->char('mesiac', 7)->primary(); // RRRR-MM
            $table->decimal('suma_usd', 10, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('titi_ai_openai_invoice');
        Schema::dropIfExists('titi_ai_fixed_cost');
    }
};
