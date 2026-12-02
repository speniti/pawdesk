<?php

declare(strict_types=1);

use App\Enums\NotificationStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Notifications\AppointmentConfirmedNotification;
use App\Notifications\Channels\TenantMailChannel;
use Carbon\Carbon;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

beforeEach(function () {
    // Mail::fake() non intercetta gli invii basati su view di MailChannel:
    // sostituiamo solo il transport tenant-mailgun sul MailManager reale con
    // ArrayTransport per verificare invii, skip, credenziali e contenuto HTML/testo.
    $this->transport = new ArrayTransport;
    $this->capturedMailerConfigs = [];

    Mail::extend('tenant-mailgun', function (array $config): ArrayTransport {
        $this->capturedMailerConfigs[] = $config;

        return $this->transport;
    });
});

test('channel skips sending and marks the log skipped when tenant has no Mailgun configured', function () {
    $tenant = Tenant::factory()->create([
        'notification_settings' => [],
    ]);

    $customer = Customer::factory()->for($tenant)->create();
    $pet = Pet::factory()->for($customer)->for($tenant)->create();
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    $notification = new AppointmentConfirmedNotification($appointment);
    $notification->createLog($customer);

    $channel = app(TenantMailChannel::class);

    expect($channel->send($customer, $notification))->toBeNull()
        ->and($this->transport->messages())->toBeEmpty();

    $log = NotificationLog::query()->where('appointment_id', $appointment->id)->first();
    expect($log->status)->toBe(NotificationStatus::Skipped)
        ->and($log->error_message)->toBe('Mailgun non configurato per il tenant.');
});

test('channel skips sending and marks the log skipped when customer has no email', function () {
    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
        ],
    ]);

    $customer = Customer::factory()->for($tenant)->create(['email' => '']);
    $pet = Pet::factory()->for($customer)->for($tenant)->create();
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    $notification = new AppointmentConfirmedNotification($appointment);
    $notification->createLog($customer);

    $channel = app(TenantMailChannel::class);

    expect($channel->send($customer, $notification))->toBeNull()
        ->and($this->transport->messages())->toBeEmpty();

    $log = NotificationLog::query()->where('appointment_id', $appointment->id)->first();
    expect($log->status)->toBe(NotificationStatus::Skipped)
        ->and($log->error_message)->toBe('Email del cliente mancante.');
});

test('channel configures runtime mailer with tenant credentials and cleans up', function () {
    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
            'mailgun_region' => 'eu',
        ],
    ]);

    $customer = Customer::factory()->for($tenant)->create();
    $pet = Pet::factory()->for($customer)->for($tenant)->create();
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    $notification = new AppointmentConfirmedNotification($appointment);
    $channel = app(TenantMailChannel::class);
    $mailerName = $tenant->mailgunMailerName();

    $sent = $channel->send($customer, $notification);

    expect($sent)->toBeInstanceOf(SentMessage::class)
        ->and($this->capturedMailerConfigs)->toBe([
            [
                'name' => $mailerName,
                'transport' => 'tenant-mailgun',
                'secret' => 'key-test-123',
                'domain' => 'example.com',
                'region' => 'eu',
            ],
        ])
        ->and(Config::get("mail.mailers.{$mailerName}"))->toBeNull();
});

test('channel delivers rendered email with tenant from address, recipient, subject, and appointment details', function () {
    $tenant = Tenant::factory()->create([
        'name' => 'Example Salone',
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
            'mail_from_address' => 'noreply@example.com',
            'mail_from_name' => 'Example Salone',
        ],
    ]);

    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
        'email' => 'mario.rossi@example.com',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create(['name' => 'Fido']);
    $service = Service::factory()->for($tenant)->create(['name' => 'Taglio pelo']);
    $startTime = Carbon::create(2026, 5, 14, 9, 5, 0);
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
    ]);
    $appointment->services()->attach($service, [
        'applied_price' => 3000,
        'duration_minutes' => 60,
    ]);

    $channel = app(TenantMailChannel::class);
    $sent = $channel->send($customer, new AppointmentConfirmedNotification($appointment));

    expect($sent)->toBeInstanceOf(SentMessage::class)
        ->and($this->transport->messages())->toHaveCount(1)
        ->and(Config::get("mail.mailers.{$tenant->mailgunMailerName()}"))->toBeNull();

    $email = $sent->getOriginalMessage();
    expect($email)->toBeInstanceOf(Email::class);
    /** @var Email $email */
    expect($email->getTo())->toHaveCount(1)
        ->and($email->getTo()[0]->getAddress())->toBe('mario.rossi@example.com')
        ->and($email->getFrom())->toHaveCount(1)
        ->and($email->getFrom()[0]->getAddress())->toBe('noreply@example.com')
        ->and($email->getFrom()[0]->getName())->toBe('Example Salone')
        ->and($email->getSubject())->toBe('Appuntamento confermato')
        ->and((string) $email->getHtmlBody())
        ->toContain('Ciao Mario Rossi,')
        ->toContain('Fido')
        ->toContain('14/05/2026')
        ->toContain('09:05')
        ->toContain('Taglio pelo')
        ->toContain('Example Salone')
        ->and((string) $email->getTextBody())
        ->toContain('Ciao Mario Rossi,')
        ->toContain('Fido')
        ->toContain('14/05/2026')
        ->toContain('09:05')
        ->toContain('Taglio pelo')
        ->toContain('Example Salone');
});

test('channel falls back to default mail from address when tenant does not configure one', function () {
    Config::set('mail.from.address', 'default@pawdesk.test');
    Config::set('mail.from.name', 'PawDesk Default');

    $tenant = Tenant::factory()->create([
        'notification_settings' => [
            'mailgun_api_key' => 'key-test-123',
            'mailgun_domain' => 'example.com',
        ],
    ]);

    $customer = Customer::factory()->for($tenant)->create([
        'email' => 'cliente@example.com',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create();
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    $channel = app(TenantMailChannel::class);
    $sent = $channel->send($customer, new AppointmentConfirmedNotification($appointment));

    expect($sent)->toBeInstanceOf(SentMessage::class);

    $email = $sent->getOriginalMessage();
    expect($email)->toBeInstanceOf(Email::class);
    /** @var Email $email */
    expect($email->getFrom())->toHaveCount(1)
        ->and($email->getFrom()[0]->getAddress())->toBe('default@pawdesk.test')
        ->and($email->getFrom()[0]->getName())->toBe('PawDesk Default');
});

test('emailTemplateData returns correct variables', function () {
    $tenant = Tenant::factory()->create(['name' => 'PawDesk Salone']);
    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create(['name' => 'Fido']);
    $service = Service::factory()->for($tenant)->create(['name' => 'Taglio pelo']);
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);
    $appointment->services()->attach($service, [
        'applied_price' => 3000,
        'duration_minutes' => 60,
    ]);

    $notification = new AppointmentConfirmedNotification($appointment);
    $data = $notification->emailTemplateData();

    expect($data['cliente_nome'])->toBe('Mario Rossi')
        ->and($data['animale_nome'])->toBe('Fido')
        ->and($data['data'])->toBe($appointment->start_time->format('d/m/Y'))
        ->and($data['ora'])->toBe($appointment->start_time->format('H:i'))
        ->and($data['servizi'])->toBe('Taglio pelo')
        ->and($data['salone_nome'])->toBe('PawDesk Salone');
});
