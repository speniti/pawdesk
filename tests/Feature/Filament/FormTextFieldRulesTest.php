<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Filament\Pages\Tenancy\EditTenantSettings;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/**
 * Canarini #279 + #317.
 *
 * #279 (array craftato → 500): FALSO POSITIVO end-to-end — l'issue era
 * stata dedotta dal codice senza esecuzione. Il vendor Filament 5.12.7
 * applica textualState() implicita (CanBeValidated, @internal) a TextInput
 * (se non numeric) e Textarea: gli array craftati producono «deve essere
 * una stringa» — textualState gira DOPO max nella catena delle rules, ma
 * max su un array conta gli elementi e passa, per cui l'effetto osservato
 * è comunque il rifiuto dell'array. I canarini restano come GUARD
 * end-to-end: se il vendor allenta textualState e l'array raggiunge il
 * model, il test diventa rosso con il 500 originale. Il Geocoder address
 * NON gode della implicita (estende Field direttamente): lo state legitimo
 * è doppio (stringa o array structured del JS) e la rule del form accetta
 * entrambi — il craft non-array è respinto, l'array non arriva mai al
 * model grazie alla normalizzazione condivisa AddressState usata da OGNI
 * mutatore che scrive il campo: CreateCustomer, FirstVisitWizard,
 * EditCustomer e l'inline creation di AppointmentForm.
 *
 * #317 (newline nei nomi): VERO difetto — un nome multilinea con «\n#
 * heading» segnava l'injection block-level residua della #290 (cosmetica,
 * nessun link possibile). La regola notRegex lo chiude alla fonte sui nomi
 * interpolati nelle email, su OGNI superficie di scrittura: cliente
 * (nome/cognome) e pet via componenti condivisi, utente (form Utenti E
 * Profilo), servizio, salone (impostazioni E registrazione). Ogni
 * superficie ha il suo canarino di rifiuto: i mutanti in-memory che
 * rimuovono una notRegex devono diventare rossi.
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
    // Anche qui il difetto è già prevenuto dalla textualState() implicita
    // del vendor («deve essere una stringa»): il canarino misura il
    // comportamento end-to-end e diventa rosso se Filament allenta la
    // textualState e l'array raggiunge il model.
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

test('the geocoder structured state flows through create and other types are rejected', function () {
    // Il Geocoder del plugin estende Field direttamente: è FUORI dalla
    // textualState() implicita del vendor (#279). Lo state legitimo è
    // DOPPIO — stringa o array structured scritto dal JS alla selezione —
    // quindi la rule del form rifiuta solo gli altri tipi, e l'array
    // legittimo arriva al mutator di CreateCustomer che lo stringifica via
    // AddressInfo.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
            'address' => [
                'placeName' => 'Via Roma 1, 20121 Milano MI',
                'address' => 'Via Roma 1',
                'houseNumber' => '1',
                'street' => 'Via Roma',
                'postcode' => '20121',
                'place' => 'Milano',
                'region' => 'Lombardia',
                'country' => 'Italia',
                'coords' => [45, 9],
            ],
        ])
        ->call('create')
        ->assertNotified();

    expect(Customer::where('email', 'mario.rossi@example.com')->first()->address)
        ->toBe('Via Roma 1, 20121 Milano MI');

    // Tipi craftati fuori dal doppio stato legitimo: errore di validazione,
    // non al model.
    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'altro.rossi@example.com',
            'phone' => '+39021234567',
            'address' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['address']);

    // Shape malformata sotto una chiave allowlistata: la rule la rifiuta
    // con la STESSA logica (isNormalizable) che i mutatori usano per
    // stringificare — il TypeError del costruttore tipizzato non raggiunge
    // mai il model (re-review r2, R1).
    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'terzo.rossi@example.com',
            'phone' => '+39021234567',
            'address' => ['placeName' => ['deep']],
        ])
        ->call('create')
        ->assertHasFormErrors(['address']);

    // Array vuoto: né stringa né structured — errore di validazione, non
    // junk-write json-encoded nella colonna (re-review r2, R2).
    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'quarto.rossi@example.com',
            'phone' => '+39021234567',
            'address' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['address']);
});

test('the inline booking creation normalizes the geocoder structured state', function () {
    // La quarta superficie di scrittura del campo (re-review r2, laravel-
    // specialist): la modale inline di creazione cliente dentro la
    // prenotazione usa essentialComponents (con la rule aperta agli array)
    // ma il suo createCustomer non aveva il guard — un operatore che
    // selezionava un indirizzo geocodificato otteneva una QueryException
    // all'INSERT. Con AddressState condiviso il flusso legittimo passa.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+393331234567',
            'address' => [
                'placeName' => 'Via Roma 1, 20121 Milano MI',
                'address' => 'Via Roma 1',
                'houseNumber' => '1',
                'street' => 'Via Roma',
                'postcode' => '20121',
                'place' => 'Milano',
                'region' => 'Lombardia',
                'country' => 'Italia',
                'coords' => [45, 9],
            ],
        ])
        ->callMountedAction();

    $customer = Customer::query()->first();

    expect($customer)->not->toBeNull()
        ->address->toBe('Via Roma 1, 20121 Milano MI');
});

test('a crafted address array cannot reach the model on edit', function () {
    // L'edit NON aveva il guard del mutator: senza di lui un array nello
    // state (structured o craftato) attraversava il save — all'UPDATE la
    // grammar json-encoda i binding array IN SILENZIO (junk-write
    // '["x"]' nella colonna), la QueryException esiste solo all'INSERT.
    // Con il guard il craft si stringifica a stringa vuota e il save passa.
    bootFilamentPanelAs($this->admin, $this->tenant);

    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'address' => 'Via Roma 1, 20121 Milano MI',
    ]);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->fillForm(['address' => ['x']])
        ->call('save')
        ->assertNotified();

    expect($customer->refresh()->address)->toBe('');
});

test('a legitimate address string on edit is stored verbatim', function () {
    // La variante stringify (non structured-only) dell'edit: la stringa
    // dello state (da DB o digitata) è legittima e passa invariata — pin
    // contro la regressione stringifyStructured su questa superficie.
    bootFilamentPanelAs($this->admin, $this->tenant);

    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'address' => 'Via Roma 1, 20121 Milano MI',
    ]);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->fillForm(['address' => 'Via Nuova 2, 20121 Milano MI'])
        ->call('save')
        ->assertNotified();

    expect($customer->refresh()->address)->toBe('Via Nuova 2, 20121 Milano MI');
});

test('a legitimate address string on the inline booking is stored verbatim', function () {
    // Pin specularo per l'inline booking: la stringa legittima digitata
    // nella modale resta nella colonna (le superfici di creazione
    // CreateCustomer/wizard invece la droppano come forged).
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+393331234567',
            'address' => 'Via Digitata a Mano 5',
        ])
        ->callMountedAction();

    expect(Customer::query()->first())
        ->not->toBeNull()
        ->address->toBe('Via Digitata a Mano 5');
});

test('names reject newline payloads with a validation error', function () {
    // #317: un nome multilinea con «\n# heading» era la surface residua
    // dell'injection block-level (cosmetica) nelle email — la regola la
    // chiude alla fonte, indipendente dalla sanificazione a valle. Le
    // superfici condividono i componenti (customer/pet) o duplicano la
    // regola (utente, servizio, salone): ogni ingresso è esercitato.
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

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Milo',
            'last_name' => "Rossi\n- item",
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
        ])
        ->call('create')
        ->assertHasFormErrors(['last_name']);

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

test('the user name rejects newline payloads from both the users form and the profile', function () {
    // Il nome utente finisce nelle email di detection admin (#160,
    // interpolate per markdown #290): il form Utenti ha la regola nel
    // UserForm, il Profilo usa il componente vendor — qui si verifica che
    // ENTRAMBI gli ingressi la applichino (#317).
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => "Mario\n# ATTENZIONE: account sospeso",
            'email' => 'nuovo.utente@example.com',
            'role' => 'staff',
        ])
        ->assertHasActionErrors(['name']);

    Livewire::test(Profile::class)
        ->fillForm(['name' => "Mario\n# ATTENZIONE: account sospeso"])
        ->call('save')
        ->assertHasFormErrors(['name']);
});

test('the service and salon names reject newline payloads', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateService::class)
        ->fillForm([
            'name' => "Taglio\n# heading",
            'category' => 'grooming',
            'duration_minutes' => 60,
            'base_price' => 2500,
            'status' => 'active',
        ])
        ->call('create')
        ->assertHasFormErrors(['name']);

    Livewire::test(EditTenantSettings::class)
        ->fillForm(['name' => "Salone\n# heading"])
        ->call('save')
        ->assertHasFormErrors(['name']);

    // L'ingresso di REGISTRAZIONE del salone usa una schema dedicata
    // (non TenantSettingsForm): il suo canarino vive in RegisterTenantTest,
    // dove il beforeEach non pre-crea la tenant (la pagina esiste solo
    // senza saloni).
});

test('legitimate punctuation in names stays accepted by the newline rule', function () {
    // Guard anti-overreach: la regola newline non deve toccare nomi
    // legittimi con punteggiatura, apostrofi o parentesi. Tab e spazi
    // restano ammessi per scelta: non producono markup block-level (#317)
    // e i nomi solo-spazi sono comunque respinti da required() via
    // TrimStrings sull'HTTP stack.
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
