<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the country selector composes the e164 number on save', function (string $country, string $national, string $expected) {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone_country' => $country,
            'phone' => $national,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Paolo')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe($expected);
})->with([
    'italian mobile' => ['IT', '333 123 4567', '+393331234567'],
    'german mobile' => ['DE', '151 23456789', '+4915123456789'],
    'french mobile' => ['FR', '612345678', '+33612345678'],
]);

test('the italian prefix is the visible default', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // The untouched selector means the operator never typed a prefix: the
    // stored number is composed with the visible Italian default.
    Livewire::test(CreateCustomer::class)
        ->assertSchemaStateSet(['phone_country' => 'IT']);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Anna',
            'last_name' => 'Neri',
            'phone' => '333 123 4567',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Anna')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+393331234567');
});

test('a full international paste keeps its own prefix', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Bruno',
            'last_name' => 'Rossi',
            // Country left on the Italian default: the paste wins, no
            // italianization ever happens.
            'phone' => '+44 20 1234 5678',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Bruno')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+442012345678');
});

test('letters in the national number are rejected', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Carla',
            'last_name' => 'Bianchi',
            'phone' => 'abc12345',
        ])
        ->call('create')
        ->assertHasFormErrors(['phone']);

    expect(Customer::query()->where('first_name', 'Carla')->first())->toBeNull();
});

test('an empty selector rejects the national number', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Dario',
            'last_name' => 'Verdi',
            'phone_country' => null,
            'phone' => '333 123 4567',
        ])
        ->call('create')
        ->assertHasFormErrors(['phone']);

    expect(Customer::query()->where('first_name', 'Dario')->first())->toBeNull();
});

test('editing a customer splits the stored number into selector and national field', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+393331234567',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->assertSchemaStateSet([
            'phone_country' => 'IT',
            'phone' => '3331234567',
        ]);
});

test('editing a customer with an unknown prefix keeps the number intact', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+8991234567',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->assertSchemaStateSet([
            'phone_country' => null,
            'phone' => '+8991234567',
        ]);
});

test('saving from the edit form recomposes the number', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+393331234567',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->fillForm([
            'phone_country' => 'FR',
            'phone' => '612345678',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($customer->refresh())
        ->phone->toBe('+33612345678');
});

test('the inline appointment creation composes the selected prefix', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Elisa',
            'last_name' => 'Gallo',
            'phone_country' => 'DE',
            'phone' => '151 23456789',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Elisa')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+4915123456789')
        ->tenant_id->toBe($this->tenant->id);
});
