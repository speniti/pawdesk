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
 */
return new class extends Migration
{
    public function down(): void
    {
        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->dropForeign(['service_id']);
        });

        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->foreign('service_id')->references('id')->on('services')->cascadeOnDelete();
        });
    }

    public function up(): void
    {
        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->dropForeign(['service_id']);
        });

        Schema::table('appointment_service', static function (Blueprint $table): void {
            $table->foreign('service_id')->references('id')->on('services')->restrictOnDelete();
        });
    }
};
