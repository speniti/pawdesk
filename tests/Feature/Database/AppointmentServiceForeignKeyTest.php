<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

/**
 * Backstop DB alla delete guard dei servizi (#244, #246): il pivot
 * `appointment_service.service_id` era `cascadeOnDelete`, quindi tinker o
 * `Service::query()->delete()` — il query builder bypassa anche i model
 * events — avrebbero distrutto in silenzio `applied_price`/`duration_minutes`
 * dello storico: dati che alimentano il Fatturato. Con RESTRICT la garanzia
 * sta nel database, non nella disciplina del codice applicativo.
 *
 * Il pin gira su SQLite (production e test condividono il driver): le FK
 * sono attive per contratto config (SqlitePragmasTest). Su MySQL/Postgres la
 * migration produce il medesimo RESTRICT.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->forTenant($this->tenant)->create();

    $appointment->services()->attach($this->service->id, [
        'applied_price' => 3000,
        'duration_minutes' => 30,
    ]);

    // Catturato prima di qualunque delete: col cascade attivo la pivot se ne
    // andrebbe con il servizio e la relationship lazy-load tornerebbe vuota.
    $this->appointmentId = $appointment->id;
});

test('the pivot pins cascade on appointment_id and restrict on service_id at the schema level', function () {
    // Pin a livello schema delle ENTRAMBE le FK del pivot: i test di
    // comportamento coprono solo service_id — un refuso realistico come
    // dropForeign(['appointment_id']) nella migration lascerebbe l'intera
    // suite verde mentre in produzione la cascade pivot→appointments
    // sparirebbe, lasciando righe pivot orfane a ogni delete di
    // appuntamento (storico staccato dal suo appuntamento).
    $fks = collect(DB::select("select \"from\", on_delete from pragma_foreign_key_list('appointment_service')"));

    // toEqual e non toBe: pragma_foreign_key_list elenca le FK in un ordine
    // proprio (service_id prima), irrilevante per la proprietà pinnata.
    expect($fks->pluck('on_delete', 'from')->all())
        ->toEqual(['appointment_id' => 'CASCADE', 'service_id' => 'RESTRICT']);
});

test('query builder delete of a service with history is rejected and keeps the pivot', function () {
    // Il query builder bypassa model events e policy: è esattamente il
    // percorso che la guard #244 non può coprire. Il messaggio è pinnato
    // per rendere il test autosufficiente: un vincolo rotto per altro motivo
    // (es. FK malformata durante il rebuild) non darebbe falso verde.
    expect(fn () => Service::query()->whereKey($this->service->id)->delete())
        ->toThrow(fn (QueryException $e) => expect($e->getPrevious()->getMessage())
            ->toContain('FOREIGN KEY constraint failed'));

    expect(Service::query()->whereKey($this->service->id)->exists())->toBeTrue();

    assertDatabaseHas('appointment_service', [
        'service_id' => $this->service->id,
        'applied_price' => 3000,
        'duration_minutes' => 30,
    ]);
});

test('model delete of a service with history is rejected and keeps the pivot', function () {
    expect(fn () => $this->service->delete())
        ->toThrow(fn (QueryException $e) => expect($e->getPrevious()->getMessage())
            ->toContain('FOREIGN KEY constraint failed'));

    expect(Service::query()->whereKey($this->service->id)->exists())->toBeTrue();

    assertDatabaseHas('appointment_service', [
        'service_id' => $this->service->id,
        'applied_price' => 3000,
        'duration_minutes' => 30,
    ]);
});

test('the fk restriction is reversible back to cascade', function () {
    // down() ripristina il comportamento pre-#246: senza storico-vincolo il
    // delete del servizio riesce e il cascade porta via la riga pivot.
    $this->artisan('migrate:rollback', [
        '--path' => database_path('migrations/2026_12_30_095158_restrict_service_deletion_on_appointment_service_table.php'),
        '--realpath' => true,
    ])->assertSuccessful();

    $this->service->delete();

    expect(Service::query()->whereKey($this->service->id)->exists())->toBeFalse()
        ->and(Appointment::query()->whereKey($this->appointmentId)->exists())->toBeTrue();

    assertDatabaseMissing('appointment_service', ['service_id' => $this->service->id]);

    $this->artisan('migrate')->assertSuccessful();
});
