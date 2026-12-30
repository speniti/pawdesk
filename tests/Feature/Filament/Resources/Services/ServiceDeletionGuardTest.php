<?php

declare(strict_types=1);

use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ServiceDeletionGuard;
use Filament\Notifications\Notification;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

/**
 * Delete guard sui servizi con storico (#244): dal #246 la FK
 * `appointment_service.service_id` è in RESTRICT a livello database, ma qui
 * si protegge l'esperienza dell'operatore — senza la guard vedrebbe un
 * errore generico invece della spiegazione, e il bulk fallirebbe a metà
 * iterazione con un errore generico invece di saltare i servizi con
 * storico ed eliminare il resto. Stessa disciplina di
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
        ->assertNotified(
            Notification::make()
                ->title('Servizio con appuntamenti nello storico')
                ->body(ServiceDeletionGuard::blockedMessage(1))
                ->danger(),
        );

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
        ->assertNotified(trans_choice(
            'filament-actions::delete.multiple.notifications.deleted_partial.title',
            1,
            ['count' => 1, 'total' => 2],
        ));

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
        ->assertNotified(trans('filament-actions::delete.multiple.notifications.deleted_none.title'));

    expect(Service::whereKey($first->id)->exists())->toBeTrue()
        ->and(Service::whereKey($second->id)->exists())->toBeTrue();

    assertDatabaseHas('appointment_service', ['service_id' => $first->id]);
    assertDatabaseHas('appointment_service', ['service_id' => $second->id]);
});

test('the bulk delete confirmation announces the services that will be skipped', function () {
    $withHistory = serviceWithAppointmentHistory($this->tenant);
    $withoutHistory = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListServices::class);

    $page->mountTableBulkAction('delete', [$withHistory, $withoutHistory]);

    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->toContain('1 servizio selezionato ha appuntamenti nello storico')
        ->and($description)->toContain('verrà saltato');
});

test('the bulk delete confirmation does not announce skips without appointment history', function () {
    $first = Service::factory()->create(['tenant_id' => $this->tenant->id]);
    $second = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListServices::class);

    $page->mountTableBulkAction('delete', [$first, $second]);

    // Il null della closure ripiega sulla descrizione di conferma di default
    // del vendor ("Sei sicuro di volerlo fare?"): ciò che contraddistingue
    // il caso pulito è l'assenza dell'avviso di skip, non il null letterale.
    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->not->toContain('appuntamenti nello storico');
});

test('the delete confirmation explains the blocked service on the edit page', function () {
    $service = serviceWithAppointmentHistory($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(EditService::class, ['record' => $service->id]);

    $page->mountAction('delete');

    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->toContain('Ha 1 appuntamento nello storico')
        ->and($description)->toContain('Archivialo per toglierlo dalla prenotazione');
});

test('a service that vanished before the guard returns false without reporting a block', function () {
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);
    $service->delete();

    $reported = false;

    $result = ServiceDeletionGuard::delete($service, function () use (&$reported): void {
        $reported = true;
    });

    expect($result)->toBeFalse()->and($reported)->toBeFalse();
});

test('the guard stays tenant-blind and blocks on a cross-tenant pivot row', function () {
    // Le FK del pivot non impongono lo stesso tenant: lo garantiscono i
    // soli path applicativi. La guardia conta qualunque riga pivot —
    // conservativo per design — e questo test pinnale l'invariante
    // data-integrity anche su stato corrotto a livello DB.
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    $foreignTenant = Tenant::factory()->create();
    $foreignAppointment = Appointment::factory()->forTenant($foreignTenant)->create();

    $foreignAppointment->services()->attach($service->id, [
        'applied_price' => 1000,
        'duration_minutes' => 10,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $reported = false;

    $result = ServiceDeletionGuard::delete($service, function () use (&$reported): void {
        $reported = true;
    });

    expect($result)->toBeFalse()->and($reported)->toBeTrue();

    assertDatabaseHas('appointment_service', ['service_id' => $service->id]);
});

test('the blocked message names the appointment count and the archive way out', function () {
    expect(ServiceDeletionGuard::blockedMessage(1))
        ->toBe('Ha 1 appuntamento nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.')
        ->and(ServiceDeletionGuard::blockedMessage(2))
        ->toBe('Ha 2 appuntamenti nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.');
});
