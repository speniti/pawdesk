<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Gender;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppointmentPriceCalculator;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('a new customer can be created inline from the appointment form', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+393331234567',
        ])
        ->callMountedAction();

    $customer = Customer::query()->first();

    expect($customer)
        ->not->toBeNull()
        ->first_name->toBe('Mario')
        ->last_name->toBe('Rossi')
        ->email->toBe('mario.rossi@example.com')
        ->phone->toBe('+393331234567')
        ->tenant_id->toBe($this->tenant->id);
});

test('inline customer creation requires the essential fields', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Email is deliberately absent from the required set (#223): the front
    // desk books with the data actually collected.
    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->callMountedAction()
        ->assertHasFormErrors(['first_name', 'last_name', 'phone']);

    expect(Customer::count())->toBe(0);
});

test('inline customer creation works without an email', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Sara',
            'last_name' => 'Gallo',
            'phone' => '+393331122334',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Sara')->first();

    expect($customer)
        ->not->toBeNull()
        ->email->toBeNull()
        ->phone->toBe('+393331122334')
        ->tenant_id->toBe($this->tenant->id);
});

test('inline customer creation rejects a duplicate email within the tenant', function () {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'mario.rossi@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+393331234567',
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['email']);

    expect(Customer::count())->toBe(1);
});

test('a new pet can be created inline for the selected customer', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm(['customer_id' => (string) $customer->id])
        ->mountAction(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->fillForm([
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'size' => Size::Medium->value,
        ])
        ->callMountedAction();

    $pet = Pet::query()->first();

    expect($pet)
        ->not->toBeNull()
        ->name->toBe('Fido')
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->sex->toBe(Gender::Unknown);
});

test('inline pet creation captures the breed the customer pronounces', function () {
    // #276: l'inline creation eredita le essentialComponents condivise col
    // wizard — la razza deve essere catturabile anche qui, stessa surface
    // di partenza per la prima telefonata.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm(['customer_id' => (string) $customer->id])
        ->mountAction(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->fillForm([
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'breed' => 'Meticcio di Husky',
            'size' => Size::Medium->value,
        ])
        ->callMountedAction();

    expect(Pet::query()->first())
        ->not->toBeNull()
        ->breed->toBe('Meticcio di Husky');
});

test('inline pet creation rejects a breed longer than the column allows', function () {
    // Same guard proof as the wizard test (#276 security review M1): the
    // maxLength fires before any write.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm(['customer_id' => (string) $customer->id])
        ->mountAction(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->fillForm([
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'breed' => str_repeat('a', 256),
            'size' => Size::Medium->value,
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['breed']);

    expect(Pet::query()->where('name', 'Fido')->first())->toBeNull();
});

test('inline pet creation requires the essential fields', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm(['customer_id' => (string) $customer->id])
        ->mountAction(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->callMountedAction()
        ->assertHasFormErrors(['name', 'species', 'size']);

    expect(Pet::count())->toBe(0);
});

test('inline pet creation with coat applies coat-specific pricing from the first appointment', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 5000,
        'duration_minutes' => 45,
        'variations' => [
            ['size' => 'medium', 'coat' => 'long', 'price' => 3500, 'duration_minutes' => 75],
        ],
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm(['customer_id' => (string) $customer->id])
        // The pet is born with its coat: the booking must pick it up
        // immediately, pricing the coat variation instead of the base.
        ->mountAction(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->fillForm([
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'sex' => Gender::Unknown->value,
            'size' => Size::Medium->value,
            'coat' => 'long',
        ])
        ->callMountedAction()
        ->fillForm([
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction();

    $pet = Pet::query()->first();
    $appointment = Appointment::latest('id')->first();
    $pivot = $appointment->services()->first()->pivot;

    expect($pet)
        ->coat->value->toBe('long')
        ->and($appointment->end_time->format('H:i'))->toBe('11:15')
        ->and($pivot->applied_price)->toBe(3500)
        ->and($pivot->duration_minutes)->toBe(75);
});

test('the customer select searches by contact details too', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->assertFormFieldExists('customer_id', function (Select $field) {
            return $field->getSearchColumns() === ['first_name', 'last_name', 'email', 'phone'];
        });
});

test('end time is required when no services are selected', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['end_time']);

    expect(Appointment::count())->toBe(0);
});

test('a forged start_time skips the end time recalculation without a 500', function (mixed $forgedStartTime) {
    // #325: il throw vendor nasce A MONTE di ogni closure app — il run-id
    // degli hook afterStateUpdated legge getState() e DateTimeStateCast::get()
    // non ha rete (probe re-review). Il picker fail-closed nullifica il
    // garbage nelle LETTURE (run-id, $get); il raw resta nello state e
    // l'errore cade su start_time per la regola date del vendor sul raw.
    // end_time con servizi selezionati resta dehydrated/validato (->saved()
    // pre-esistente) ma non-required → nullable → nessun errore su di lui.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $forgedStartTime,
            'services' => [(string) $service->id],
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['start_time']);

    expect(Appointment::count())->toBe(0);
})->with([
    'stringa malformata' => ['99-99-9999'],
    // TypeError/ErrorException vector: il vendor set() li lascia passare,
    // il wrapper li cattura (re-review security).
    'array forgiato' => [['2026-06-01']],
]);

test('a crafted end_time with services filled is ignored in favour of the server recalculation', function () {
    // Ruling #328: ->saved() rimosso — end_time disabled (servizi pieni) non
    // è più dehydrated: il valore craftato non raggiunge né la validazione né
    // il salvataggio e l'end_time arriva dal ricalcolo server-side.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'duration_minutes' => 30]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
            'end_time' => '99-99-9999',
        ])
        ->callMountedAction();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)->not->toBeNull()
        ->and($appointment->end_time->format('H:i'))->toBe('10:30');
});

test('removing all services keeps the end time editable instead of clearing it', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'duration_minutes' => 60]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);
    $appointment->services()->sync(
        AppointmentPriceCalculator::buildPivotData(
            Service::whereKey($service->id)->get(),
            $pet,
        ),
    );

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['services' => null]);

    $component->assertFormFieldExists('end_time', function (DateTimePicker $field) {
        // Without services the end must stay visible and manually editable,
        // keeping the existing value instead of being cleared.
        return ! $field->isDisabled() && filled($field->getState());
    });

    $component->callMountedAction();

    expect($appointment->refresh())
        ->end_time->format('H:i')->toBe('11:00')
        ->and($appointment->services()->count())->toBe(0);
});

test('an email already used by another tenant is accepted when creating inline', function () {
    $otherTenant = Tenant::factory()->create();
    Customer::factory()->create([
        'tenant_id' => $otherTenant->id,
        'email' => 'mario.rossi@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+393331234567',
        ])
        ->callMountedAction();

    $customer = Customer::query()->where('tenant_id', $this->tenant->id)->first();

    expect($customer)
        ->not->toBeNull()
        ->email->toBe('mario.rossi@example.com')
        // The panel tenancy scope hides the foreign customer from plain
        // queries at this point: count without it to see both rows.
        ->and(Customer::withoutGlobalScopes()->count())->toBe(2);
});

test('pruning every incompatible service keeps the end time instead of clearing it', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $shortCoatPet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'coat' => 'short',
    ]);
    $longCoatPet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'coat' => 'long',
    ]);
    $shortCoatService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'duration_minutes' => 60,
        'coat' => 'short',
    ]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $shortCoatPet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);
    $appointment->services()->sync(
        AppointmentPriceCalculator::buildPivotData(
            Service::whereKey($shortCoatService->id)->get(),
            $shortCoatPet,
        ),
    );

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Switching to the long-coat pet prunes the only service: the end time
    // must survive through the same guard as a manual removal, and the
    // emptied list must reach the save path so the pivot is detached.
    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['pet_id' => (string) $longCoatPet->id])
        ->callMountedAction();

    expect($appointment->refresh())
        ->end_time->format('H:i')->toBe('11:00')
        ->and($appointment->services()->count())->toBe(0);
});

test('blanking the end time of a serviceless appointment is rejected in edit', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['end_time' => null])
        ->callMountedAction()
        ->assertHasFormErrors(['end_time']);

    expect($appointment->refresh())
        ->end_time->format('H:i')->toBe('11:00');
});

test('an end time before the start time is rejected', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(14, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->subHour()->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['end_time']);

    expect(Appointment::count())->toBe(0);
});
