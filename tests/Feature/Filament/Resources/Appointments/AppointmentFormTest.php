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

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->callMountedAction()
        ->assertHasFormErrors(['first_name', 'last_name', 'email', 'phone']);

    expect(Customer::count())->toBe(0);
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
        // Senza servizi la fine deve restare visibile e modificabile a mano,
        // partendo dal valore già presente invece che azzerata.
        return ! $field->isDisabled() && filled($field->getState());
    });

    $component->callMountedAction();

    expect($appointment->refresh())
        ->end_time->format('H:i')->toBe('11:00')
        ->and($appointment->services()->count())->toBe(0);
});
