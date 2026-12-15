<?php

declare(strict_types=1);

use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ServiceDeletionGuard;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

/**
 * Delete guard sui servizi con storico (#244): il pivot `appointment_service`
 * è in cascadeOnDelete, quindi un servizio eliminato porterebbe via i prezzi
 * e le durate registrati di ogni appuntamento passato. Stessa disciplina di
 * UsersTable::removeUser(): transazione + lock, fallimento per-record nel
 * bulk, spiegazione all'operatore invece della distruzione silenziosa.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

function serviceWithAppointmentHistory(Tenant $tenant, int $appliedPrice = 3000, int $durationMinutes = 30): Service
{
    $service = Service::factory()->create(['tenant_id' => $tenant->id]);

    $appointment = Appointment::factory()->forTenant($tenant)->create();

    $appointment->services()->attach($service->id, [
        'applied_price' => $appliedPrice,
        'duration_minutes' => $durationMinutes,
    ]);

    return $service;
}

test('deleting a service with appointment history is blocked and explained', function () {
    $service = serviceWithAppointmentHistory($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditService::class, ['record' => $service->id])
        ->callAction('delete')
        ->assertNotified('Servizio con appuntamenti nello storico');

    expect(Service::whereKey($service->id)->exists())->toBeTrue();

    assertDatabaseHas('appointment_service', [
        'service_id' => $service->id,
        'applied_price' => 3000,
        'duration_minutes' => 30,
    ]);
});

test('bulk deleting skips services with history and removes the rest', function () {
    $withHistory = serviceWithAppointmentHistory($this->tenant);
    $withoutHistory = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListServices::class)
        ->callTableBulkAction('delete', [$withHistory, $withoutHistory])
        ->assertNotified();

    expect(Service::whereKey($withHistory->id)->exists())->toBeTrue()
        ->and(Service::whereKey($withoutHistory->id)->exists())->toBeFalse();

    assertDatabaseHas('appointment_service', ['service_id' => $withHistory->id]);
});

test('bulk deleting only services with history removes nothing', function () {
    $first = serviceWithAppointmentHistory($this->tenant);
    $second = serviceWithAppointmentHistory($this->tenant, appliedPrice: 1500, durationMinutes: 15);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListServices::class)
        ->callTableBulkAction('delete', [$first, $second])
        ->assertNotified();

    expect(Service::whereKey($first->id)->exists())->toBeTrue()
        ->and(Service::whereKey($second->id)->exists())->toBeTrue();

    assertDatabaseHas('appointment_service', ['service_id' => $first->id]);
    assertDatabaseHas('appointment_service', ['service_id' => $second->id]);
});

test('the blocked message names the appointment count and the archive way out', function () {
    expect(ServiceDeletionGuard::blockedMessage(1))
        ->toBe('Ha 1 appuntamento nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.')
        ->and(ServiceDeletionGuard::blockedMessage(2))
        ->toBe('Ha 2 appuntamenti nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.');
});
