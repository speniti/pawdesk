<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdminDemotedNotification;
use App\Notifications\AdminGrantedNotification;
use App\Notifications\AppointmentRequestedNotification;
use App\Notifications\EmailChangeAppliedNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Notifications\PrivacyPolicyNotification;
use App\Notifications\SessionsRevokedNotification;
use Illuminate\Mail\Markdown;

/**
 * Canarino #290: i nomi di pet/cliente/servizio/tenant e i dati utente
 * interpolati nei template email passano per Markdown::parse() — un nome
 * «[Clicca qui](https://evil.example)» (maxLength 255, nessun vincolo di
 * charset) diventava un link reale nel body: canale di phishing indiretto
 * verso i clienti del salone. I valori restano VERBATIM (zero perdita di
 * contenuto): la sintassi markdown del nome non è attiva né distrutta.
 *
 * I marker negativi guardano il SOLO payload (href/src sull'host canarino):
 * «<a href»/«<img» generici vacuiano perché il tema mail li contiene
 * sempre (header, logo), e i tag letterali vacuiano per gli attributi
 * inline dell'inliner. La discriminante contro i mutanti del charset è il
 * VERBATIM: se la sintassi si attivasse (emphasis, code, image, pipe in
 * cella), il testo letterale sparisce dal rendering.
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

    $notification = new AppointmentRequestedNotification($appointment);
    $rendered = (string) $notification->toMail($appointment->customer)->render();

    // Nessun link e nessuna immagine realizzati dal payload, da nessun
    // campo anagrafico. La guard src= è difesa generica per un payload
    // immagine futuro: il mutante «! non escapato» è benigno per
    // costruzione del CommonMark — l'escape di [ ] ( ) da solo tiene
    // inerti link e immagini.
    expect($rendered)->not->toContain('href="https://evil.example"')
        ->and($rendered)->not->toContain('src="https://evil.example"');

    // I nomi restano leggibili come testo letterale: zero perdita di contenuto.
    expect($rendered)->toContain('[Clicca qui](https://evil.example)')
        ->and($rendered)->toContain('[Adotta ora](https://evil.example)')
        ->and($rendered)->toContain('[Sconto](https://evil.example)')
        ->and($rendered)->toContain('[Salone](https://evil.example)');

    // L'SMS consuma emailTemplateData() RAW: nessun backslash verso il
    // canale Vonage, che non passa per alcun parser markdown (l'SMS
    // interpola animale e salone, non il cliente).
    $sms = $notification->toVonage($appointment->customer)->content;
    expect($sms)->not->toContain('\\(')
        ->and($sms)->not->toContain('\\[')
        ->and($sms)->toContain('[Adotta ora](https://evil.example)')
        ->and($sms)->toContain('[Salone](https://evil.example)');

    // Trade-off documentato sul sanitizer: nella text part (renderText non
    // esegue il parser) gli escape RESTANO visibili — cristallizzato qui
    // perché nessun refactor «sistemi» i backslash silenziosamente. I dati
    // sono mailTemplateData(): quelli realmente passati ai template.
    $textPart = app(Markdown::class)->renderText(
        'emails.appointments.requested',
        $notification->mailTemplateData(),
    );
    expect((string) $textPart)->toContain('Ciao Drake \\[Clicca qui\\]\\(https://evil.example\\),');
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
    // Il device SessionsRevokedNotification è la user agent header del
    // client (bytewise arbitraria): l'interpolazione nel body passa per
    // Markdown::parse — il canarino la simula con sintassi link.
    $sessions = (string) (new SessionsRevokedNotification(2, '[Chrome](https://evil.example)'))
        ->toMail(User::factory()->create())
        ->render();

    $actor = User::factory()->create(['name' => '[Attore](https://evil.example)']);
    $target = User::factory()->create(['email' => 'bersaglio@example.com']);
    $tenant = Tenant::factory()->create(['name' => '[Salone](https://evil.example)']);

    $granted = (string) (new AdminGrantedNotification($actor, $target, $tenant, true))
        ->toMail($target)
        ->render();

    $demoted = (string) (new AdminDemotedNotification($actor, $target, $tenant))
        ->toMail($target)
        ->render();

    expect($sessions)->not->toContain('href="https://evil.example"')
        ->and($sessions)->toContain('[Chrome](https://evil.example)')
        ->and($granted)->not->toContain('href="https://evil.example"')
        ->and($granted)->toContain('[Attore](https://evil.example)')
        ->and($granted)->toContain('[Salone](https://evil.example)')
        ->and($demoted)->not->toContain('href="https://evil.example"')
        ->and($demoted)->toContain('[Attore](https://evil.example)');
});

test('email change emails keep markdown-injected addresses as inert text', function () {
    // I char del set attivo sono attext RFC-validi nella local part
    // («x`y`z*w@example.com» passa la validation email): il newEmail è
    // input utente reale, interpolato nel body di notice e applied. Il
    // backtick è appaiato: sotto il mutante drop-backtick il code span si
    // attiva e il verbatim sparisce.
    $newEmail = 'x`y`z*w@example.com';

    $notice = (string) (new EmailChangeNoticeNotification($newEmail, 'https://example.com/cancel'))
        ->toMail(User::factory()->create())
        ->render();

    $applied = (string) (new EmailChangeAppliedNotification($newEmail))
        ->toMail(User::factory()->create())
        ->render();

    expect($notice)->not->toContain('<code')
        ->and($notice)->toContain('x`y`z*w@example.com')
        ->and($applied)->not->toContain('<code')
        ->and($applied)->toContain('x`y`z*w@example.com');
});

test('legitimate punctuation in names survives verbatim without markdown rendering', function () {
    $tenant = Tenant::factory()->create(['name' => 'Salone Bau']);
    $customer = Customer::factory()->for($tenant)->create([
        'last_name' => 'Lenny (Sons) *Sgray*',
    ]);
    $pet = Pet::factory()->for($customer)->for($tenant)->create([
        // Emphasis a bordo parola e inline code: i mutanti «charset
        // ridotto» (drop _/`) emergono solo da questo payload.
        'name' => 'Fido _sub_ `cmd`',
    ]);
    $service = Service::factory()->for($tenant)->create([
        // La pipe interpolata in una CELLA REALE di mail::table è l'unico
        // modo di uccidere il mutante «drop |»: in paragrafo sarebbe inerte.
        'name' => 'Toelettatura | Extra',
    ]);

    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);
    $appointment->services()->attach($service, ['applied_price' => 3000, 'duration_minutes' => 30]);

    $rendered = (string) (new AppointmentRequestedNotification($appointment))
        ->toMail($customer)
        ->render();

    // Emphasis e code span non attivi; la tabella dei dettagli resta a 2
    // colonne con la pipe letterale nella cella dei servizi.
    expect($rendered)->toContain('Lenny (Sons) *Sgray*')
        ->and($rendered)->toContain('Fido _sub_ `cmd`')
        ->and($rendered)->toContain('Toelettatura | Extra');
});
