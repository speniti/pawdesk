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

    // Entrambi gli id: senza la whereColumn tenant il cross-tenant (membro
    // di ALTRO tenant) sparirebbe dal report e il test resterebbe verde per
    // il motivo sbagliato.
    $this->artisan('app:audit-appointment-groomers')
        ->assertFailed()
        ->expectsOutputToContain((string) $orphan->id)
        ->expectsOutputToContain((string) $crossAppointment->id);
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
        ->doesntExpectOutputToContain((string) $groomer->id);
});
