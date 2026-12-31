<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdminGrantedNotification;
use App\Notifications\AppointmentRequestedNotification;
use App\Notifications\PrivacyPolicyNotification;
use App\Notifications\SessionsRevokedNotification;

/**
 * Canarino #290: i nomi di pet/cliente/servizio/tenant e i dati utente
 * interpolati nei template email passano per Markdown::parse() — un nome
 * «[Clicca qui](https://evil.example)» (maxLength 255, nessun vincolo di
 * charset) diventava un link reale nel body: canale di phishing indiretto
 * verso i clienti del salone. I valori restano VERBATIM (zero perdita di
 * contenuto): la sintassi markdown del nome non è attiva né distrutta.
 */
function createMarkdownInjectionAppointment(Tenant $tenant): Appointment
{
    $customer = Customer::factory()->for($tenant)->create([
        'first_name' => 'Drake',
        'last_name' => '[Clicca qui](https://evil.example)',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create([
        'name' => '[Adotta ora](https://evil.example)',
    ]);
    $service = Service::factory()->for($tenant)->create([
        'name' => '[Sconto](https://evil.example)',
    ]);

    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);
    $appointment->services()->attach($service, ['applied_price' => 3000, 'duration_minutes' => 30]);

    return $appointment;
}

test('appointment email keeps markdown-injected names as inert text', function () {
    $tenant = Tenant::factory()->create(['name' => '[Salone](https://evil.example)']);
    $appointment = createMarkdownInjectionAppointment($tenant);

    $rendered = (string) (new AppointmentRequestedNotification($appointment))
        ->toMail($appointment->customer)
        ->render();

    // Nessun link realizzato dal payload, da nessun campo anagrafico.
    expect($rendered)->not->toContain('href="https://evil.example"');

    // I nomi restano leggibili come testo letterale: zero perdita di contenuto.
    expect($rendered)->toContain('[Clicca qui](https://evil.example)')
        ->and($rendered)->toContain('[Adotta ora](https://evil.example)')
        ->and($rendered)->toContain('[Sconto](https://evil.example)')
        ->and($rendered)->toContain('[Salone](https://evil.example)');
});

test('privacy policy email keeps markdown-injected names as inert text', function () {
    $tenant = Tenant::factory()->create(['name' => '[Salone](https://evil.example)']);
    $customer = Customer::factory()->for($tenant)->create([
        'last_name' => '[Clicca qui](https://evil.example)',
    ]);

    $rendered = (string) (new PrivacyPolicyNotification($tenant))
        ->toMail($customer)
        ->render();

    expect($rendered)->not->toContain('href="https://evil.example"')
        ->and($rendered)->toContain('[Clicca qui](https://evil.example)')
        ->and($rendered)->toContain('[Salone](https://evil.example)');
});

test('detection emails keep markdown-injected user data as inert text', function () {
    // Il device SessionsRevokedNotification è una user agent string: sotto
    // controllo del client, non solo di un utente autenticato.
    $sessions = (string) (new SessionsRevokedNotification(2, '[Chrome](https://evil.example)'))
        ->toMail(User::factory()->create())
        ->render();

    $actor = User::factory()->create(['name' => '[Attore](https://evil.example)']);
    $target = User::factory()->create(['email' => 'bersaglio@example.com']);
    $tenant = Tenant::factory()->create(['name' => '[Salone](https://evil.example)']);

    $granted = (string) (new AdminGrantedNotification($actor, $target, $tenant, true))
        ->toMail($target)
        ->render();

    expect($sessions)->not->toContain('href="https://evil.example"')
        ->and($sessions)->toContain('[Chrome](https://evil.example)')
        ->and($granted)->not->toContain('href="https://evil.example"')
        ->and($granted)->toContain('[Attore](https://evil.example)')
        ->and($granted)->toContain('[Salone](https://evil.example)');
});

test('legitimate punctuation in names survives verbatim without markdown rendering', function () {
    $tenant = Tenant::factory()->create(['name' => 'Salone Bau']);
    $customer = Customer::factory()->for($tenant)->create([
        'last_name' => 'Lenny (Sons) *Sgray*',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create([
        'name' => 'C:\\Users\\Fido',
    ]);

    $rendered = (string) (new AppointmentRequestedNotification(
        Appointment::factory()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'pet_id' => $pet->id,
        ])
    ))->toMail($customer)->render();

    // Emphasis e link non attivi: i caratteri sono testo, non sintassi.
    expect($rendered)->not->toContain('<em>')
        ->and($rendered)->not->toContain('<strong>')
        ->and($rendered)->toContain('Lenny (Sons) *Sgray*')
        ->and($rendered)->toContain('C:\\Users\\Fido');
});
