<?php

declare(strict_types=1);

use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Filament\Resources\Pets\Pages\EditPet;
use App\Filament\Resources\Pets\Pages\ListPets;
use App\Filament\Resources\Pets\Pages\ViewPet;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->otherTenant = Tenant::factory()->create();

    $this->foreignCustomer = Customer::factory()->create(['tenant_id' => $this->otherTenant->id]);
    $this->foreignPet = Pet::factory()->create([
        'customer_id' => $this->foreignCustomer->id,
        'tenant_id' => $this->otherTenant->id,
        'name' => 'CaneDiUnAltroTenant',
    ]);

    $ownCustomer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->pet = Pet::factory()->create([
        'customer_id' => $ownCustomer->id,
        'tenant_id' => $this->tenant->id,
        'name' => 'Fido',
    ]);
});

test('pet list is scoped to the current tenant', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // The foreign pet genuinely exists outside the tenancy scope.
    expect(Pet::withoutGlobalScopes()->findOrFail($this->foreignPet->id))
        ->tenant_id->toBe($this->otherTenant->id);

    Livewire::test(ListPets::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$this->pet])
        ->assertCanNotSeeTableRecords([$this->foreignPet])
        ->assertDontSee('CaneDiUnAltroTenant');
});

test('pet view page returns 404 for a foreign tenant pet', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ViewPet::class, ['record' => $this->foreignPet->id])
        ->assertStatus(404);
});

test('pet edit page returns 404 for a foreign tenant pet', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditPet::class, ['record' => $this->foreignPet->id])
        ->assertStatus(404);

    // The foreign record exists and is untouched.
    expect(Pet::withoutGlobalScopes()->findOrFail($this->foreignPet->id))
        ->name->toBe('CaneDiUnAltroTenant');
});

test('bulk delete with foreign record ids only deletes own tenant pets', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Simulates a crafted bulk request mixing foreign and own record keys:
    // the selected records are re-resolved through the tenancy-scoped table
    // query, so only the own pet is deleted.
    Livewire::test(ListPets::class)
        ->callTableBulkAction('delete', [$this->pet->id, $this->foreignPet->id]);

    expect(Pet::withoutGlobalScopes()->find($this->foreignPet->id))->not->toBeNull()
        ->and(Pet::withoutGlobalScopes()->find($this->pet->id))->toBeNull();
});

test('pet creation rejects a customer id from another tenant', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Payload Livewire crafted: il Select non propone mai clienti di altri
    // tenant perché il global scope tenancy del pannello (Panel.php:133 →
    // BelongsToTenant::registerTenancyModelGlobalScope) filtra ogni query
    // del modello resource, inclusa quella con cui Filament valida il
    // submitted del Select::relationship (sql log: `where tenant_id in (?)`,
    // errore "Proprietario selezionato non è valido", zero righe create).
    // La #215 indicava questo punto come sfruttabile: su main non lo è —
    // la review M1.2 aveva letto i modelli (Customer senza global scope
    // proprio) senza il meccanismo runtime del pannello (ruling 30/12/2026:
    // chiusa come non sfruttabile, nessun modifyQueryUsing ridondante).
    // Il test è il guard: se il vendor cambia meccanismo o lo scope viene
    // disattivato, suona prima che un pet finisca legato a un cliente
    // esterno. Fuori dal panel lo scope è no-op per dichiarazione vendor:
    // qualunque futuro percorso non-panel con input non fidato deve
    // scopingarsi da sé.
    Livewire::test(CreatePet::class)
        ->fillForm([
            'customer_id' => $this->foreignCustomer->id,
            'name' => 'Crafted',
            'species' => 'dog',
            'sex' => 'm',
            'size' => 'large',
        ])
        ->call('create')
        ->assertHasFormErrors(['customer_id']);

    expect(Pet::withoutGlobalScopes()->where('name', 'Crafted')->exists())->toBeFalse();
});
