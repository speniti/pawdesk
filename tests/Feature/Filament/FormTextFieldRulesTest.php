<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

/**
 * Canarini #279 + #317.
 *
 * #279 (array craftato → 500): FALSO POSITIVO end-to-end — l'issue era
 * stata dedotta dal codice senza esecuzione. Il vendor Filament 5.12.7
 * applica textualState() implicita a TextInput (se non numeric) e Textarea
 * (CanBeValidated.php:463, @internal): gli array craftati producono
 * «deve essere una stringa» prima di ogni regola di lunghezza. I canarini
 * restano come GUARD end-to-end: se il vendor o un campo future scappa
 * dalla rule implicita, il test diventa rosso con il 500 originale.
 *
 * #317 (newline nei nomi): VERO difetto — un nome multilinea con «\n#
 * heading» segnava l'injection block-level residua della #290 (cosmetica,
 * nessun link possibile). La regola notRegex lo chiude alla fonte sui 5
 * nomi interpolati nelle email: cliente (nome/cognome), pet, utente,
 * servizio, salone.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('a crafted array on a nullable text field is a validation error, not a server error', function () {
    // Il caso citato dall'issue #279 (breed in PetForm): max su un array
    // conta gli elementi e passa — senza la rule string l'array arriva al
    // model e l'utente vede un 500.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreatePet::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'name' => 'Buddy',
            'species' => 'dog',
            'breed' => ['x'],
            'sex' => 'm',
        ])
        ->call('create')
        ->assertHasFormErrors(['breed']);
});

test('a crafted array on a required text field is a validation error, not a server error', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => ['x'],
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
        ])
        ->call('create')
        ->assertHasFormErrors(['first_name']);
});

test('a crafted array on an email field is a validation error, not a server error', function () {
    // La stessa classe di difetto se la rule tipizzata butta TypeError su
    // array: il canarino misura il comportamento reale.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => ['x'],
            'phone' => '+39021234567',
        ])
        ->call('create')
        ->assertHasFormErrors(['email']);
});

test('names reject newline payloads with a validation error', function () {
    // #317: un nome multilinea con «\n# heading» era la surface residua
    // dell'injection block-level (cosmetica) nelle email — la regola la
    // chiude alla fonte, indipendente dalla sanificazione a valle.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => "Milo\n# ATTENZIONE: account sospeso",
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
        ])
        ->call('create')
        ->assertHasFormErrors(['first_name']);

    Livewire::test(CreatePet::class)
        ->fillForm([
            'customer_id' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id,
            'name' => "Buddy\n- item",
            'species' => 'dog',
            'sex' => 'm',
        ])
        ->call('create')
        ->assertHasFormErrors(['name']);
});

test('legitimate punctuation in names stays accepted by the newline rule', function () {
    // Guard anti-overreach: la regola newline non deve toccare nomi
    // legittimi con punteggiatura, apostrofi o parentesi.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => "Milo O'Brien",
            'last_name' => 'Rossi (papà)',
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
        ])
        ->call('create')
        ->assertNotified();

    $customer = Customer::where('email', 'mario.rossi@example.com')->first();

    expect($customer)->not->toBeNull()
        ->and($customer->first_name)->toBe("Milo O'Brien")
        ->and($customer->last_name)->toBe('Rossi (papà)');
});
