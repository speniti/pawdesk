<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('reports appointments whose groomer is not a member of their tenant', function () {
    // Le due classi che l'audit copre: il riferimento cross-tenant forgiato
    // (storico pre-#237, creato bypassando le guardie come una riga
    // scritta prima del fix) e l'orfano da DETACH della membership —
    // nullOnDelete scatta solo sulla DELETE dell'utente, non sul detach
    // della pivot tenant_user.
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();

    $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $tenant->id]);

    $foreignGroomer = User::factory()->admin()->forTenant($otherTenant)->create();
    $detachedGroomer = User::factory()->admin()->forTenant($tenant)->create();

    $crossAppointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'user_id' => $foreignGroomer->id,
    ]);
    $orphan = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'user_id' => $detachedGroomer->id,
    ]);

    // Il detach: l'utente esiste ma non è più membro del tenant.
    DB::table('tenant_user')
        ->where('tenant_id', $tenant->id)
        ->where('user_id', $detachedGroomer->id)
        ->delete();

    // Un membro del tenant SENZA appuntamenti: uccide la mutazione che
    // perde la correlazione user_id (il predicato ridotto a "il tenant ha
    // membri" filtra tutte le righe del tenant 1 dopo il detach → report
    // vuoto → SUCCESS → assertFailed RED).
    User::factory()->admin()->forTenant($tenant)->create();

    // Un toelettatore null è il contratto #237: l'audit NON lo reporta —
    // pin anche per la mutazione che perde il whereNotNull.
    Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    // Entrambi gli id nel report e il CONTEGGIO nel messaggio: la whereColumn
    // tenant perduta riduce il report alla sola riga orfana ("1 appointment(s)")
    // — il conteggio la uccide anche se gli id collidono con le altre colonne
    // (id a una cifra collidono con tenant_id/user_id nel rendering).
    $this->artisan('app:audit-appointment-groomers')
        ->assertFailed()
        ->expectsOutputToContain((string) $orphan->id)
        ->expectsOutputToContain((string) $crossAppointment->id)
        ->expectsOutputToContain('2 appointment(s) reference');
});

test('passes when every groomer is a member of its tenant', function () {
    $tenant = Tenant::factory()->create();
    $groomer = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $tenant->id]);

    Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'user_id' => $groomer->id,
    ]);

    $this->artisan('app:audit-appointment-groomers')
        ->assertSuccessful()
        ->expectsOutputToContain('No appointment references')
        ->doesntExpectOutputToContain((string) $groomer->id);
});
