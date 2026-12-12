<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

function createCustomerWithPhone(string $phone): ?Customer
{
    bootFilamentPanelAs(test()->admin, test()->tenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone' => $phone,
        ])
        ->call('create');

    return Customer::query()->where('first_name', 'Paolo')->first();
}

test('phone is normalized from human formatting on save', function (string $input, string $expected) {
    $customer = createCustomerWithPhone($input);

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe($expected);
})->with([
    'spaces' => ['+39 333 123 4567', '+393331234567'],
    '0039 prefix' => ['0039 333 123 4567', '+393331234567'],
    'parentheses and dashes' => ['(+39) 333-123-4567', '+393331234567'],
    'dots and spaces' => ['+39.333.123.4567', '+393331234567'],
    'already canonical stays untouched' => ['+393331234567', '+393331234567'],
]);

test('a number without an international prefix is rejected with no record', function () {
    $customer = createCustomerWithPhone('333 123 4567');

    // No auto-append of the Italian prefix: a foreign number without '+'
    // must not get silently italianized, so the operator fixes the input.
    expect($customer)->toBeNull();
});

test('the inline appointment creation normalizes the phone too', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(App\Filament\Widgets\AppointmentCalendar::class)
        ->mountAction('create')
        ->mountAction(Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('customer_id'))
        ->fillForm([
            'first_name' => 'Sara',
            'last_name' => 'Gallo',
            'phone' => '+39 333 122 3334',
        ])
        ->callMountedAction();

    $customer = Customer::query()->where('first_name', 'Sara')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+393331223334')
        ->tenant_id->toBe($this->tenant->id);
});
