<?php

declare(strict_types=1);

use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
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

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone_country' => $country,
            'phone' => $national,
        ])
        ->callMountedAction()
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
    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->assertSchemaStateSet(['phone_country' => 'IT']);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Anna',
            'last_name' => 'Neri',
            'phone' => '333 123 4567',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Anna')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+393331234567');
});

test('the country selector is hidden on the italian default', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->assertFormFieldExists('phone_country', fn ($field) => $field->isHidden())
        ->assertActionVisible(TestAction::make('revealCountry')->schemaComponent('phone'));
});

test('the reveal action empties the country and shows the selector', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->callAction(TestAction::make('revealCountry')->schemaComponent('phone'));

    $component->assertSchemaStateSet(['phone_country' => null])
        ->assertFormFieldExists('phone_country', fn ($field) => ! $field->isHidden())
        ->assertActionHidden(TestAction::make('revealCountry')->schemaComponent('phone'));
});

test('choosing italy hides the selector again', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->callAction(TestAction::make('revealCountry')->schemaComponent('phone'))
        ->fillForm(['phone_country' => 'IT'])
        ->assertFormFieldExists('phone_country', fn ($field) => $field->isHidden());
});

test('a full international paste keeps its own prefix', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Bruno',
            'last_name' => 'Rossi',
            // Country left on the Italian default: the paste wins, no
            // italianization ever happens.
            'phone' => '+44 20 1234 5678',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Bruno')->first();

    expect($customer)
        ->not->toBeNull()
        ->phone->toBe('+442012345678');
});

test('letters in the national number are rejected', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Carla',
            'last_name' => 'Bianchi',
            'phone' => 'abc12345',
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['phone']);

    expect(Customer::query()->where('first_name', 'Carla')->first())->toBeNull();
});

test('an empty selector rejects the national number', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Dario',
            'last_name' => 'Verdi',
            'phone_country' => null,
            'phone' => '333 123 4567',
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['phone']);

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

    // A regular Italian customer proves the negative case is really
    // exercised: a different record, a different id.
    $italian = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+393331234567',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->assertSchemaStateSet([
            'phone_country' => null,
            'phone' => '+8991234567',
        ])
        ->assertFormFieldExists('phone_country', fn ($field) => ! $field->isHidden())
        ->assertSee('Numero internazionale non riconosciuto');

    Livewire::test(EditCustomer::class, ['record' => $italian->id])
        ->assertSchemaStateSet([
            'phone_country' => 'IT',
            'phone' => '3331234567',
        ])
        ->assertDontSee('Numero internazionale non riconosciuto');
});

test('editing a customer with a foreign prefix reveals the selector pre-selected', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+33612345678',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->assertSchemaStateSet(['phone_country' => 'FR'])
        ->assertFormFieldExists('phone_country', fn ($field) => ! $field->isHidden());
});

test('choosing the country deduplicates a pasted same-prefix number', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Paste the full Italian number, then reveal and pick Italy: the exact
    // '+39' prefix is removed from the display because compose would add it
    // back bit-identically. A different country never touches the paste.
    $component = Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Fabio',
            'last_name' => 'Conti',
            'phone' => '+39 333 123 4567',
        ])
        ->callAction(TestAction::make('revealCountry')->schemaComponent('phone'))
        // The explicit set is the real Livewire update that triggers the
        // dedup hook — and inside a mounted action the wizard state lives
        // under the action's data path, not under the flat page form.
        ->set('mountedActions.0.data.phone_country', 'IT');

    $component->assertSchemaStateSet(['phone' => '333 123 4567'])
        // Picking Italy again hides the selector: the visibility derives
        // from the value itself (auto-hide, #231).
        ->assertFormFieldExists('phone_country', fn ($field) => $field->isHidden());

    // A pasted foreign number never gets deduplicated: DE does not match
    // the '+44' prefix, so the display stays untouched. The explicit set()
    // is the real Livewire update that triggers the dedup hook (fillForm
    // disables the state-update hooks for testing).
    $component->fillForm([
        'first_name' => 'Fabio',
        'last_name' => 'Conti',
        'phone_country' => 'FR',
        'phone' => '+44 20 1234 5678',
    ])
        ->set('mountedActions.0.data.phone_country', 'DE')
        ->assertSchemaStateSet(['phone' => '+44 20 1234 5678'])
        ->assertFormFieldExists('phone_country', fn ($field) => ! $field->isHidden());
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
