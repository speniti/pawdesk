<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Models\User;
use App\Support\DeletionImpact;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseMissing;

/**
 * L'avviso informativo della delete (#306, ruling: niente blocco): l'operatore
 * vede i conteggi della cascata prima di confermare — le FK sono tutte
 * cascadeOnDelete e il diritto all'oblio GDPR rende la cancellazione un
 * diritto, non qualcosa da bloccare (a differenza dei Services, che hanno
 * l'archiviazione come via d'uscita e la guard bloccante #244).
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

function customerWithTwoPetsAndHistory(Tenant $tenant): Customer
{
    $customer = Customer::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Mario', 'last_name' => 'Rossi']);

    foreach (range(1, 2) as $index) {
        $pet = Pet::factory()->create([
            'customer_id' => $customer->id,
            'tenant_id' => $tenant->id,
            'name' => "Pet{$index}",
        ]);

        $appointment = Appointment::factory()->forTenant($tenant)->create([
            'customer_id' => $customer->id,
            'pet_id' => $pet->id,
        ]);

        Treatment::factory()->forAppointment($appointment)->create([
            'customer_id' => $customer->id,
            'pet_id' => $pet->id,
        ]);
    }

    return $customer;
}

function nakedCustomer(Tenant $tenant): Customer
{
    return Customer::factory()->create(['tenant_id' => $tenant->id]);
}

test('the edit page delete modal announces the connected entities count', function () {
    $customer = customerWithTwoPetsAndHistory($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(EditCustomer::class, ['record' => $customer->id]);
    $page->mountAction('delete');

    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->toContain('Mario Rossi')
        ->toContain('2 animali')
        ->toContain('2 appuntamenti')
        ->toContain('2 trattamenti')
        ->toContain('irreversibile');
});

test('the edit page delete modal for a naked customer keeps the vendor default confirmation', function () {
    $customer = nakedCustomer($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(EditCustomer::class, ['record' => $customer->id]);
    $page->mountAction('delete');

    // La closure null ripiega sulla conferma default del vendor: il pin
    // pina la catena completa (closure → fallback), più forte del null.
    expect($page->instance()->getMountedAction()?->getModalDescription())->toBe('Sei sicuro di volerlo fare?');
});

test('deleting a customer through the edit page cascades pets and appointments', function () {
    // Pin documentale: l'avviso descrive una cascata reale — la delete
    // rimuove l'intero storico collegato (comportamento cascade delle FK).
    $customer = customerWithTwoPetsAndHistory($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('delete')
        ->assertSuccessful();

    expect(Pet::withoutGlobalScopes()->where('customer_id', $customer->id)->exists())->toBeFalse()
        ->and(Appointment::withoutGlobalScopes()->where('customer_id', $customer->id)->exists())->toBeFalse()
        ->and(Treatment::withoutGlobalScopes()->where('customer_id', $customer->id)->exists())->toBeFalse();

    assertDatabaseMissing('customers', ['id' => $customer->id]);
});

test('the customers bulk delete modal announces how many customers carry history', function () {
    $withHistory = customerWithTwoPetsAndHistory($this->tenant);
    $naked = nakedCustomer($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListCustomers::class);
    $page->mountTableBulkAction('delete', [$withHistory, $naked]);

    $description = (string) $page->instance()->getMountedTableBulkAction()?->getModalDescription();

    expect($description)->toContain('1 cliente selezionato')
        ->toContain('storico');
});

test('the customers bulk delete modal stays silent when nothing is connected', function () {
    $first = nakedCustomer($this->tenant);
    $second = nakedCustomer($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListCustomers::class);
    $page->mountTableBulkAction('delete', [$first, $second]);

    // Il null della closure ripiega sulla conferma default del vendor: il
    // caso pulito è l'assenza dell'avviso, non il null letterale (come
    // nel #244).
    expect($page->instance()->getMountedTableBulkAction()?->getModalDescription())->toBe('Sei sicuro di volerlo fare?');
});

test('the message omits zero counts and joins the remaining ones with e', function () {
    // Combinazione parziale (2 animali + 1 appuntamento, 0 trattamenti): pinna
    // il ramo dei null in unit() e il join a due elementi «X e Y».
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'first_name' => 'Anna', 'last_name' => 'Bianchi']);

    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    Appointment::factory()->forTenant($this->tenant)->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    expect(DeletionImpact::customerMessage($customer))
        ->toContain('1 animale e 1 appuntamento')
        ->not->toContain('trattament')
        ->and(DeletionImpact::petMessage($pet))
        ->toContain('1 appuntamento')
        ->not->toContain('trattament');
});
