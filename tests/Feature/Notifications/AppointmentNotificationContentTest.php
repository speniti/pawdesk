<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Notifications\AppointmentCancelledNotification;
use App\Notifications\AppointmentCompletedNotification;
use App\Notifications\AppointmentConfirmedNotification;
use App\Notifications\AppointmentRequestedNotification;
use App\Notifications\BaseAppointmentNotification;
use Carbon\Carbon;

function createAppointmentForContentTest(): Appointment
{
    $tenant = Tenant::factory()->create(['name' => 'Salone Bau']);
    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
        'email' => 'mario.rossi@example.com',
        'phone' => '+393331234567',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create(['name' => 'Fido']);
    $bath = Service::factory()->for($tenant)->create(['name' => 'Bagno']);
    $nails = Service::factory()->for($tenant)->create(['name' => 'Taglio unghie']);

    $startTime = Carbon::create(2026, 5, 14, 9, 5, 0);

    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
    ]);

    $appointment->services()->attach($bath, ['applied_price' => 3000, 'duration_minutes' => 45]);
    $appointment->services()->attach($nails, ['applied_price' => 1500, 'duration_minutes' => 15]);

    return $appointment;
}

test('appointment notifications render expected SMS and Italian email content', function (
    string $notificationClass,
    string $expectedType,
    string $expectedSubject,
    string $expectedSms,
    array $expectedEmailFragments,
) {
    $appointment = createAppointmentForContentTest();
    $customer = $appointment->customer;

    /** @var BaseAppointmentNotification $notification */
    $notification = new $notificationClass($appointment);

    expect($notification->notificationType())->toBe($expectedType)
        ->and($notification->toVonage($customer)->content)->toBe($expectedSms);

    $mail = $notification->toMail($customer);
    $rendered = (string) $mail->render();

    expect($mail->subject)->toBe($expectedSubject);

    foreach ($expectedEmailFragments as $fragment) {
        expect($rendered)->toContain($fragment);
    }
})->with([
    'confirmed' => [
        AppointmentConfirmedNotification::class,
        'appointment_confirmed',
        'Appuntamento confermato',
        'PawDesk: appuntamento confermato per Fido il 14/05/2026 alle 09:05. (Bagno, Taglio unghie) Salone Bau',
        [
            'Appuntamento confermato',
            'Ciao Mario Rossi,',
            'Fido',
            'è stato confermato.',
            '14/05/2026',
            '09:05',
            'Bagno, Taglio unghie',
            'Salone Bau',
        ],
    ],
    'cancelled' => [
        AppointmentCancelledNotification::class,
        'appointment_cancelled',
        'Appuntamento cancellato',
        "PawDesk: l'appuntamento del 14/05/2026 alle 09:05 per Fido e' stato annullato. Salone Bau",
        [
            'Appuntamento cancellato',
            'Ciao Mario Rossi,',
            'Fido',
            '14/05/2026',
            '09:05',
            'è stato cancellato.',
            'Salone Bau',
        ],
    ],
    'completed' => [
        AppointmentCompletedNotification::class,
        'appointment_completed',
        'Appuntamento completato',
        'PawDesk: grazie per la visita di Fido! A presto. Salone Bau',
        [
            'Appuntamento completato',
            'Ciao Mario Rossi,',
            'Fido',
            'è stato completato.',
            '14/05/2026',
            '09:05',
            'Bagno, Taglio unghie',
            'Salone Bau',
        ],
    ],
    'requested (dormant)' => [
        AppointmentRequestedNotification::class,
        'appointment_requested',
        'Nuova richiesta di appuntamento',
        'PawDesk: richiesta appuntamento per Fido il 14/05/2026 alle 09:05. Ti confermeremo presto. Salone Bau',
        [
            'Nuova richiesta di appuntamento',
            'Ciao Mario Rossi,',
            'Fido',
            'abbiamo ricevuto la tua richiesta di appuntamento',
            '14/05/2026',
            '09:05',
            'Bagno, Taglio unghie',
            'Salone Bau',
        ],
    ],
]);

test('email HTML escapes special characters while SMS stays unescaped plain text', function () {
    $tenant = Tenant::factory()->create(['name' => 'Bau & Miao']);
    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => "Luca D'Amico",
        'last_name' => '<script>alert(1)</script>',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create(['name' => 'Rex & Co']);
    $service = Service::factory()->for($tenant)->create(['name' => 'Bagno & Spazzola']);
    $startTime = Carbon::create(2026, 5, 14, 9, 5, 0);

    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHour(),
    ]);
    $appointment->services()->attach($service, ['applied_price' => 3000, 'duration_minutes' => 60]);

    $notification = new AppointmentConfirmedNotification($appointment);

    expect($notification->toVonage($customer)->content)
        ->toBe('PawDesk: appuntamento confermato per Rex & Co il 14/05/2026 alle 09:05. (Bagno & Spazzola) Bau & Miao');

    $rendered = (string) $notification->toMail($customer)->render();

    expect($rendered)
        ->not->toContain('<script>alert(1)</script>')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('Rex &amp; Co')
        ->toContain('Bau &amp; Miao');
});
