<?php

declare(strict_types=1);

use App\Filament\Resources\Pets\Pages\EditPet;
use App\Filament\Resources\Pets\Pages\ListPets;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Models\User;
use Livewire\Livewire;

/**
 * L'avviso informativo della delete dei pet (#306): il messaggio elenca
 * appuntamenti e trattamenti collegati (gli animali non si contano — il pet
 * È l'entità eliminata). Ruling: niente blocco, diritto all'oblio GDPR.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
});

function petWithHistory(Tenant $tenant, Customer $customer, string $name = 'Fido'): Pet
{
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $tenant->id, 'name' => $name]);

    $appointment = Appointment::factory()->forTenant($tenant)->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    Treatment::factory()->forAppointment($appointment)->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    return $pet;
}

function nakedPet(Tenant $tenant, Customer $customer, string $name = 'Nudo'): Pet
{
    return Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $tenant->id, 'name' => $name]);
}

test('the edit pet page delete modal announces appointments and treatments', function () {
    $pet = petWithHistory($this->tenant, $this->customer);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(EditPet::class, ['record' => $pet->id]);
    $page->mountAction('delete');

    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->toContain('Fido')
        ->toContain('1 appuntamento')
        ->toContain('1 trattamento')
        ->toContain('irreversibile')
        ->not->toContain('animale');
});

test('the edit pet page delete modal for a pet without history keeps the vendor default', function () {
    $pet = nakedPet($this->tenant, $this->customer);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(EditPet::class, ['record' => $pet->id]);
    $page->mountAction('delete');

    // La closure null ripiega sulla conferma default del vendor: il pin
    // pina la catena completa (closure → fallback), più forte del null.
    expect($page->instance()->getMountedAction()?->getModalDescription())->toBe('Sei sicuro di volerlo fare?');
});

test('the pets bulk delete modal announces how many pets carry history', function () {
    $withHistory = petWithHistory($this->tenant, $this->customer);
    $naked = nakedPet($this->tenant, $this->customer);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListPets::class);
    $page->mountTableBulkAction('delete', [$withHistory, $naked]);

    $description = (string) $page->instance()->getMountedTableBulkAction()?->getModalDescription();

    expect($description)->toContain('1 animale selezionato')
        ->toContain('storico');
});

test('the pets bulk delete modal stays silent when nothing is connected', function () {
    $first = nakedPet($this->tenant, $this->customer, 'Uno');
    $second = nakedPet($this->tenant, $this->customer, 'Due');

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListPets::class);
    $page->mountTableBulkAction('delete', [$first, $second]);

    // Il null della closure ripiega sulla conferma default del vendor: il
    // caso pulito è l'assenza dell'avviso, non il null letterale (come
    // nel #244).
    expect($page->instance()->getMountedTableBulkAction()?->getModalDescription())->toBe('Sei sicuro di volerlo fare?');
});
