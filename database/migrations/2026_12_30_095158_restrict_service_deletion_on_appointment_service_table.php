<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backstop DB alla delete guard dei servizi (#244, #246): il pivot
 * `appointment_service.service_id` era `cascadeOnDelete` — tinker o
 * `Service::query()->delete()` (il query builder bypassa anche i model
 * events) avrebbero distrutto in silenzio `applied_price`/`duration_minutes`
 * dello storico, dati che alimentano il Fatturato. RESTRICT rifiuta la
 * cancellazione a livello database: la garanzia non dipende più dalla
 * disciplina del codice applicativo. Le superfici UI non cambiano: la guard
 * #244 elimina solo servizi senza storico, e non esiste flusso in-app che
 * farebbe scattare il restrict durante il cascade `tenants → services`
 * (verificato dal security review di #244). Se un domani l'account deletion
 * dovesse rimuovere servizi con storico, dovrà eliminarne prima e
 * esplicitamente le dipendenze: il vincolo resta.
 *
 * Su SQLite (driver di produzione) Laravel 13 esegue il rebuild della
 * tabella con un singolo `alter` (`SQLiteGrammar::compileAlter`): copia le
 * righe in una tabella temporanea e la rinomina, senza toccare colonne né
 * indici. Il drop e la ricreazione della FK stanno nella STESSA closure
 * perché su SQLite la migration non gira in transazione: un solo rebuild
 * invece di due, con una sola finestra di esposizione (consueta per ogni
 * alter migration SQLite; stesso pattern già accettato in-repo col
 * dropColumn di DropMarketingConsentFromCustomers, e su centinaia di righe
 * dura millisecondi). Se un domani l'account deletion dovesse rimuovere
 * servizi con storico, dovrà eliminarne prima e esplicitamente le
 * dipendenze: il vincolo resta.
 */
return new class extends Migration
{
    public function down(): void
    {
        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->dropForeign(['service_id']);
            $table->foreign('service_id')->references('id')->on('services')->cascadeOnDelete();
        });
    }

    public function up(): void
    {
        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->dropForeign(['service_id']);
            $table->foreign('service_id')->references('id')->on('services')->restrictOnDelete();
        });
    }
};
