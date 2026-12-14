<?php

declare(strict_types=1);

use App\Enums\NotificationStatus;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PrivacyPolicyNotification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('a customer can be created without an email', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Anna',
            'last_name' => 'Neri',
            'phone' => '+393331234567',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Anna')->first();

    expect($customer)
        ->not->toBeNull()
        ->email->toBeNull()
        ->tenant_id->toBe($this->tenant->id);
});

test('a typed-then-cleared email is stored as null, not an empty string', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Anna',
            'last_name' => 'Neri',
            'phone' => '+393331234567',
            'email' => 'annuleri@example.com',
        ])
        ->fillForm(['email' => null])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('first_name', 'Anna')->first();

    // NULL and '' must never diverge: the composite unique treats '' as a
    // real value (two '' would collide) and whereNull reporting would miss
    // '' rows.
    expect($customer)
        ->not->toBeNull()
        ->email->toBeNull();
});

test('the composite unique constraint survives the migration rebuild at the database level', function () {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'db.duplicata@example.com',
    ]);

    // Bypasses the form rule entirely: only the migrated index itself can
    // reject this insert.
    expect(fn () => DB::table('customers')->insert([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Duplicato',
        'last_name' => 'Db',
        'email' => 'db.duplicata@example.com',
        'phone' => '+393330001112',
        'preferred_channel' => 'email',
        'preferences' => '[]',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('duplicate emails within a tenant are still rejected', function () {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'duplicata@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Marco',
            'last_name' => 'Bianchi',
            'phone' => '+393337654321',
            'email' => 'duplicata@example.com',
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['email']);
});

test('two email-less customers can coexist in the same tenant', function () {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Luca',
            'last_name' => 'Verdi',
            'phone' => '+393330001112',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Customer::query()->whereNull('email')->where('tenant_id', $this->tenant->id)->count())->toBe(2);
});

test('the communication modal disables the email channel for customers without an email', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->assertFormFieldExists('preferred_channel', fn ($field) => $field->isOptionDisabled('email', 'Email'));
});

test('the communication modal keeps the email channel available with an email', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'con.email@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->assertFormFieldExists('preferred_channel', fn ($field) => ! $field->isOptionDisabled('email', 'Email'));
});

test('confirming the inherited default email channel without an email is rejected', function () {
    // The inheritance case: the customer never chose the channel — it is
    // the model default ('email') already persisted on an email-less row.
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
        'preferred_channel' => 'email',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->callMountedAction()
        ->assertHasFormErrors(['preferred_channel']);

    expect($customer->refresh())
        ->preferred_channel->value->toBe('email');
});

test('confirming the email channel without an email is rejected', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
        'preferred_channel' => 'sms',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->fillForm(['preferred_channel' => 'email'])
        ->callMountedAction()
        ->assertHasFormErrors(['preferred_channel']);

    expect($customer->refresh())
        ->preferred_channel->value->toBe('sms');
});

test('confirming the sms channel without an email works', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
        'preferred_channel' => 'email',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->mountAction('communication')
        ->fillForm(['preferred_channel' => 'sms'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($customer->refresh())
        ->preferred_channel->value->toBe('sms');
});

test('an email-less customer on the mail channel gets the notification skipped, not sent', function () {
    // No Notification::fake() here: the assertion is about the real channel
    // resolving the skip before any send.

    // Mailgun configured: without it the channel would skip for the wrong
    // reason (provider credentials) and never reach the missing-email guard.
    $this->tenant->update([
        'notification_settings' => [
            'mailgun_api_key' => 'key-'.Str::random(12),
            'mailgun_domain' => 'mg.example.com',
        ],
    ]);

    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
        'preferred_channel' => 'email',
    ]);

    $notification = new PrivacyPolicyNotification($this->tenant);
    $notification->createLog($customer);

    $customer->notify($notification);

    // The fail-soft contract of TenantMailChannel: no crash, no send, and
    // the pending log entry is marked skipped with the reason.
    $log = $customer->notificationLogs()->latest('id')->first();

    expect($log)
        ->not->toBeNull()
        ->status->toBe(NotificationStatus::Skipped)
        ->error_message->toBe('Email del cliente mancante.');
});
