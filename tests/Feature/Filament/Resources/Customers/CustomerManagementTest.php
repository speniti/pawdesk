<?php

declare(strict_types=1);

use App\Enums\PreferredChannel;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('admin can create a customer', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '+39021234567',
        ])
        ->callMountedAction()
        ->assertNotified();

    $customer = Customer::where('email', 'mario.rossi@example.com')->first();

    expect($customer)->not->toBeNull()
        ->and($customer->first_name)->toBe('Mario')
        ->and($customer->last_name)->toBe('Rossi')
        ->and($customer->gdpr_policy_sent_at)->toBeNull();
});

test('admin can update a customer', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '+39021234567',
    ]);
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->fillForm([
            'first_name' => 'Luigi',
            'last_name' => 'Bianchi',
            'email' => $customer->email,
            'phone' => '+39021234567',
        ])
        ->call('save')
        ->assertNotified();

    expect($customer->refresh()->first_name)->toBe('Luigi');
});

test('admin can delete a customer', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('delete')
        ->assertNotified();

    expect(Customer::find($customer->id))->toBeNull();
});

test('duplicate email for same tenant fails validation', function () {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'shared@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'shared@example.com',
            'phone' => '+39021234567',
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['email']);
});

test('duplicate email for different tenant is allowed', function () {
    $otherTenant = Tenant::factory()->create();
    Customer::factory()->create([
        'tenant_id' => $otherTenant->id,
        'email' => 'shared@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'shared@example.com',
            'phone' => '+39021234567',
        ])
        ->callMountedAction()
        ->assertNotified();

    expect(Customer::withoutGlobalScopes()->where('email', 'shared@example.com')->count())->toBe(2);
});

test('communication action updates channel to email or sms and rejects unimplemented whatsapp', function () {
    $customer = Customer::factory()->for($this->tenant)->create([
        'preferred_channel' => PreferredChannel::Email,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('communication', data: ['preferred_channel' => PreferredChannel::Sms->value])
        ->assertHasNoActionErrors()
        ->assertNotified();

    expect($customer->refresh()->preferred_channel)->toBe(PreferredChannel::Sms);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('communication', data: ['preferred_channel' => PreferredChannel::Whatsapp->value])
        ->assertHasActionErrors(['preferred_channel']);

    expect($customer->refresh()->preferred_channel)->toBe(PreferredChannel::Sms);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('communication', data: ['preferred_channel' => PreferredChannel::Email->value])
        ->assertHasNoActionErrors()
        ->assertNotified();

    expect($customer->refresh()->preferred_channel)->toBe(PreferredChannel::Email);
});

test('communication action handles legacy whatsapp customer and requires selecting email or sms', function () {
    $customer = Customer::factory()->for($this->tenant)->create([
        'preferred_channel' => PreferredChannel::Whatsapp,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->callMountedAction()
        ->assertHasActionErrors(['preferred_channel']);

    expect($customer->refresh()->preferred_channel)->toBe(PreferredChannel::Whatsapp);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('communication', data: ['preferred_channel' => PreferredChannel::Email->value])
        ->assertHasNoActionErrors()
        ->assertNotified();

    expect($customer->refresh()->preferred_channel)->toBe(PreferredChannel::Email);
});

test('customers table preferred channel filter exposes enum options with whatsapp fallback label', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->assertTableFilterExists('preferred_channel', function (SelectFilter $tableFilter) {
            $options = $tableFilter->getOptions();

            expect($options)->toHaveKey('whatsapp')
                ->and($options['whatsapp'])->toBe('WhatsApp (fallback email)')
                ->and($options)->toHaveCount(count(PreferredChannel::cases()));

            return true;
        });
});

test('customers table has no marketing consent filter', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $table = Livewire::test(ListCustomers::class)->instance()->getTable();

    expect($table->getFilter('marketing_consent_at', withHidden: true))->toBeNull()
        ->and(array_keys($table->getFilters(withHidden: true)))->toBe(['preferred_channel', 'without_appointments']);
});
