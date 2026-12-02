<?php

declare(strict_types=1);

use App\Enums\NotificationStatus;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

beforeEach(function () {
    $this->transport = new ArrayTransport;

    Mail::extend('tenant-mailgun', fn (): ArrayTransport => $this->transport);
});

function sendPrivacyPolicy(Customer $customer, User $user, Tenant $tenant)
{
    bootFilamentPanelAs($user, $tenant);

    return Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->callAction('send-privacy-policy');
}

test('azione invia l\'informativa, marca il log sent e aggiorna gdpr_policy_sent_at', function () {
    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
        ],
    ]);
    $admin = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->for($tenant)->create(['gdpr_policy_sent_at' => null]);

    sendPrivacyPolicy($customer, $admin, $tenant)->assertNotified();

    $customer->refresh();

    expect($this->transport->messages())->toHaveCount(1)
        ->and($customer->gdpr_policy_sent_at)->not->toBeNull();

    $log = NotificationLog::query()->where('customer_id', $customer->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->type)->toBe('privacy_policy')
        ->and($log->channel)->toBe('mail')
        ->and($log->status)->toBe(NotificationStatus::Sent)
        ->and($log->sent_at)->not->toBeNull()
        ->and($log->appointment_id)->toBeNull();
});

test('azione non imposta gdpr_policy_sent_at se il transport fallisce durante l\'invio', function () {
    Mail::extend('tenant-mailgun', fn (): TransportInterface => new class implements TransportInterface
    {
        public function __toString(): string
        {
            return 'failing-mailgun';
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SymfonySentMessage
        {
            throw new TransportException('Mailgun unavailable');
        }
    });

    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
        ],
    ]);
    $admin = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->for($tenant)->create(['gdpr_policy_sent_at' => null]);

    expect(fn () => sendPrivacyPolicy($customer, $admin, $tenant))
        ->toThrow(TransportException::class, 'Mailgun unavailable');

    $customer->refresh();
    $log = NotificationLog::query()->where('customer_id', $customer->id)->first();

    expect($customer->gdpr_policy_sent_at)->toBeNull()
        ->and($log)->not->toBeNull()
        ->and($log->status)->toBe(NotificationStatus::Pending);
});

test('azione non invia e non aggiorna quando il cliente non ha email', function () {
    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
        ],
    ]);
    $admin = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->for($tenant)->create([
        'email' => '',
        'gdpr_policy_sent_at' => null,
    ]);

    sendPrivacyPolicy($customer, $admin, $tenant)->assertNotified();

    $customer->refresh();

    expect($this->transport->messages())->toBeEmpty()
        ->and($customer->gdpr_policy_sent_at)->toBeNull()
        ->and(NotificationLog::query()->where('customer_id', $customer->id)->exists())->toBeFalse();
});

test('azione non invia quando Mailgun non è configurato per il salone', function () {
    $tenant = Tenant::factory()->create(['notification_settings' => []]);
    $admin = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->for($tenant)->create(['gdpr_policy_sent_at' => null]);

    sendPrivacyPolicy($customer, $admin, $tenant)->assertNotified();

    $customer->refresh();

    expect($this->transport->messages())->toBeEmpty()
        ->and($customer->gdpr_policy_sent_at)->toBeNull()
        ->and(NotificationLog::query()->where('customer_id', $customer->id)->exists())->toBeFalse();
});

test('in ambiente locale l\'azione invia anche senza Mailgun configurato', function () {
    app()->detectEnvironment(fn () => 'local');

    $tenant = Tenant::factory()->create(['notification_settings' => []]);
    $admin = User::factory()->admin()->forTenant($tenant)->create();
    $customer = Customer::factory()->for($tenant)->create(['gdpr_policy_sent_at' => null]);

    sendPrivacyPolicy($customer, $admin, $tenant)->assertNotified();

    $customer->refresh();

    expect($customer->gdpr_policy_sent_at)->not->toBeNull();

    $log = NotificationLog::query()->where('customer_id', $customer->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->type)->toBe('privacy_policy')
        ->and($log->status)->toBe(NotificationStatus::Sent);
});
