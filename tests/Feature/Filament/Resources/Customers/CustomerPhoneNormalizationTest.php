<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\CreateCustomer;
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

    return Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone' => $phone,
        ])
        ->call('create');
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

    // No auto-append of the Italian prefix: a foreign number without '+'
    // must not get silently italianized, so the operator fixes the input.
    // '+0039...' has a plus in the wrong place and stays rejected too.
    $component->assertHasFormErrors(['phone']);

    expect(Customer::query()->where('first_name', 'Paolo')->first())->toBeNull();
})->with([
    'no international prefix' => ['333 123 4567'],
    'plus before the 00 prefix' => ['+0039 333 123 4567'],
]);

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
