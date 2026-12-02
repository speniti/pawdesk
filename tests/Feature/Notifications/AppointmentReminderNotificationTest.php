<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\PreferredChannel;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Notifications\AppointmentReminderNotification;
use App\Notifications\Channels\TenantVonageChannel;
use App\Services\VonageSmsSender;
use Carbon\Carbon;

function createReminderAppointment(Carbon $startTime, array $tenantOverrides = []): Appointment
{
    $tenant = Tenant::factory()->create(array_merge([
        'name' => 'Salone Bau',
    ], $tenantOverrides));
    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
        'email' => 'mario.rossi@example.com',
        'phone' => '+393331234567',
        'preferred_channel' => PreferredChannel::Sms,
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create(['name' => 'Fido']);
    $bath = Service::factory()->for($tenant)->create(['name' => 'Bagno']);
    $nails = Service::factory()->for($tenant)->create(['name' => 'Taglio unghie']);

    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'status' => AppointmentStatus::Confirmed->value,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
    ]);

    $appointment->services()->attach($bath, ['applied_price' => 3000, 'duration_minutes' => 45]);
    $appointment->services()->attach($nails, ['applied_price' => 1500, 'duration_minutes' => 15]);

    return $appointment;
}

test('24h reminder renders Italian email and SMS content with tomorrow date and time', function () {
    $this->travelTo(Carbon::create(2026, 5, 13, 10, 0, 0));

    $appointment = createReminderAppointment(Carbon::create(2026, 5, 14, 9, 5, 0));
    $customer = $appointment->customer;

    $notification = new AppointmentReminderNotification($appointment, 24);

    expect($notification->notificationType())->toBe('appointment_reminder_24h')
        ->and($notification->getAppointment()->id)->toBe($appointment->id)
        ->and($notification->toVonage($customer)->content)
        ->toBe('PawDesk: promemoria, appuntamento per Fido domani (14/05/2026 alle 09:05). (Bagno, Taglio unghie) Salone Bau');

    $mail = $notification->toMail($customer);
    $rendered = (string) $mail->render();

    expect($mail->subject)->toBe('Promemoria appuntamento')
        ->and($rendered)
        ->toContain('Promemoria appuntamento')
        ->toContain('Ciao Mario Rossi,')
        ->toContain('Fido')
        ->toContain('di domani.')
        ->not->toContain('di oggi.')
        ->toContain('14/05/2026')
        ->toContain('09:05')
        ->toContain('Bagno, Taglio unghie')
        ->toContain('Salone Bau');
});

test('24h catch-up reminder for a same-day appointment uses today label instead of tomorrow', function () {
    $this->travelTo(Carbon::create(2026, 5, 14, 8, 0, 0));

    $appointment = createReminderAppointment(Carbon::create(2026, 5, 14, 15, 0, 0));
    $customer = $appointment->customer;

    $notification = new AppointmentReminderNotification($appointment, 24);

    expect($notification->notificationType())->toBe('appointment_reminder_24h')
        ->and($notification->toVonage($customer)->content)
        ->toBe('PawDesk: promemoria, appuntamento per Fido oggi (14/05/2026 alle 15:00). (Bagno, Taglio unghie) Salone Bau');

    $mail = $notification->toMail($customer);
    $rendered = (string) $mail->render();

    expect($mail->subject)->toBe('Promemoria appuntamento')
        ->and($rendered)
        ->toContain('di oggi.')
        ->not->toContain('di domani.')
        ->toContain('14/05/2026')
        ->toContain('15:00');
});

test('1h reminder renders Italian email and SMS content with today date and time', function () {
    $this->travelTo(Carbon::create(2026, 5, 14, 8, 15, 0));

    $appointment = createReminderAppointment(Carbon::create(2026, 5, 14, 9, 5, 0));
    $customer = $appointment->customer;

    $notification = new AppointmentReminderNotification($appointment, 1);

    expect($notification->notificationType())->toBe('appointment_reminder_1h')
        ->and($notification->toVonage($customer)->content)
        ->toBe('PawDesk: promemoria, appuntamento per Fido oggi (14/05/2026 alle 09:05). (Bagno, Taglio unghie) Salone Bau');

    $mail = $notification->toMail($customer);
    $rendered = (string) $mail->render();

    expect($mail->subject)->toBe('Promemoria appuntamento')
        ->and($rendered)
        ->toContain('Promemoria appuntamento')
        ->toContain('Ciao Mario Rossi,')
        ->toContain('Fido')
        ->toContain('di oggi.')
        ->not->toContain('di domani.')
        ->toContain('14/05/2026')
        ->toContain('09:05')
        ->toContain('Bagno, Taglio unghie')
        ->toContain('Salone Bau');
});

test('reminder sent via TenantVonageChannel delivers expected recipient, sender, and formatted SMS text', function () {
    $this->travelTo(Carbon::create(2026, 5, 13, 10, 0, 0));

    $appointment = createReminderAppointment(Carbon::create(2026, 5, 14, 15, 30, 0), [
        'notification_settings' => [
            'vonage_api_key' => 'vonage-key',
            'vonage_api_secret' => 'vonage-secret',
            'vonage_sms_sender_id' => 'SaloneBau',
        ],
    ]);
    $customer = $appointment->customer;

    $sent = null;
    $this->mock(VonageSmsSender::class, function ($mock) use (&$sent) {
        $mock->shouldReceive('send')
            ->once()
            ->andReturnUsing(function (Tenant $tenant, string $to, string $content, ?string $from) use (&$sent) {
                $sent = [
                    'tenant_id' => $tenant->id,
                    'to' => $to,
                    'content' => $content,
                    'from' => $from,
                ];

                return null;
            });
    });

    $channel = app(TenantVonageChannel::class);
    $result = $channel->send($customer, new AppointmentReminderNotification($appointment, 24));

    expect($result)->toBeTrue()
        ->and($sent)->toBe([
            'tenant_id' => $appointment->tenant_id,
            'to' => '+393331234567',
            'content' => 'PawDesk: promemoria, appuntamento per Fido domani (14/05/2026 alle 15:30). (Bagno, Taglio unghie) Salone Bau',
            'from' => 'SaloneBau',
        ]);
});
