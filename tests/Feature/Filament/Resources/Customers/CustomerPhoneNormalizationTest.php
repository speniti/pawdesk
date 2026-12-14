<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

function createCustomerWithPhone(string $phone): Testable
{
    bootFilamentPanelAs(test()->admin, test()->tenant);

    // The first-visit wizard action is the only customer creation surface
    // since the full-page form was replaced (rework ruling on #240).
    return Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone' => $phone,
        ])
        ->callMountedAction();
}

test('phone is normalized from human formatting on save', function (string $input, string $expected) {
    $component = createCustomerWithPhone($input);

    $component->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Paolo')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe($expected);
})->with([
    'spaces' => ['+39 333 123 4567', '+393331234567'],
    '0039 prefix' => ['0039 333 123 4567', '+393331234567'],
    'parentheses and dashes' => ['(+39) 333-123-4567', '+393331234567'],
    'dots and spaces' => ['+39.333.123.4567', '+393331234567'],
    // Real-world paste artifacts from address books and dialers.
    'non-breaking space' => ["\u{00A0}+39 333 123 4567", '+393331234567'],
    'newline separator' => ["+39\n333 123 4567", '+393331234567'],
    'already canonical stays untouched' => ['+393331234567', '+393331234567'],
]);

test('a number that cannot normalize to E.164 is rejected', function (string $input) {
    $component = createCustomerWithPhone($input);

    // A bare national number is no longer an error case: the country
    // selector composes it (#230). A plus in the wrong place — '+0039...'
    // — stays rejected: the number is not E.164 and no auto-append ever
    // italianizes a typed prefix.
    $component->assertHasActionErrors(['phone']);

    expect(Customer::query()->where('first_name', 'Paolo')->first())->toBeNull();
})->with([
    'plus before the 00 prefix' => ['+0039 333 123 4567'],
]);

test('a bare national number is composed with the italian default prefix', function () {
    // The #230 feature: the operator never types the international prefix.
    $component = createCustomerWithPhone('333 123 4567');

    $component->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Paolo')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+393331234567');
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
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Sara')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+393331223334')
        ->tenant_id->toBe($this->tenant->id);
});
