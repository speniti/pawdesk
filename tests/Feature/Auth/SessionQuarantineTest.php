<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\SessionStepUp;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Drawer\Utils;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

test('mfa session at the absolute cap enters quarantine instead of expiring', function () {
    // Al cap di 72h una sessione MFA-privilegiata NON muore: entra in
    // quarantena — redirect alla step-up, identità ancora viva, stamp di
    // ingresso scritto e lavoro in corso memorizzato in url.intended (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    travelTo($loginAt->copy()->addHours(72));

    get("/{$tenant->slug}")
        ->assertRedirect('/auth/session-step-up');

    assertAuthenticatedAs($user);

    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($loginAt->copy()->addHours(72)->timestamp)
        ->and(session('url.intended'))->toBe(url("/{$tenant->slug}"));
});

test('every authenticated route in quarantine routes to the step-up page without refreshing the stamp', function () {
    // Il gate copre TUTTO: dashboard e pagine resource instradano alla
    // step-up, e lo stamp di ingresso NON viene mai riscritto — la vita
    // della quarantena è governata dal TTL fisso, non dall'uso (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    get("/{$tenant->slug}")->assertRedirect('/auth/session-step-up');
    get("/{$tenant->slug}/customers")->assertRedirect('/auth/session-step-up');

    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($quarantineAt->timestamp);
});

test('expired quarantine ttl hard-expires the session', function () {
    // La quarantena ha un termine certo: superato il TTL lo stamp non viene
    // rinfrescato dall'uso (test precedente) e la sessione muore — riga
    // cancellata, guest, banner di scadenza su /login (#174).
    //
    // Il pin della riga richiede il driver DATABASE (quello di produzione,
    // #159): è invalidate() → migrate(true) → destroy() a cancellarla.
    // Il client di test NON mantiene i cookie tra le richieste: il cookie
    // di sessione cifrato va fornito esplicitamente, altrimenti ogni
    // richiesta genererebbe un id nuovo e il destroy colpirebbe una riga
    // che non esiste (debug 03/12/2026, probe SQL).
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());

    // withCookie cifra il valore al volo (prepareCookiesForRequest), nello
    // stesso formato che EncryptCookies decifra lato applicazione.
    $this->withCookie((string) config('session.cookie'), $sessionId);

    travelTo($quarantineAt->copy()->addSeconds(EnforceSessionLifetime::QUARANTINE_TTL_SECONDS));

    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();

    get('/login')
        ->assertOk()
        ->assertSee('La tua sessione è scaduta. Effettua nuovamente l\'accesso.');
});

test('losing the mfa privilege mid-quarantine hard-expires the session', function (callable $mutateUser) {
    // La quarantena esiste SOLO per le sessioni MFA-privilegiate: se il
    // privilegio muore in quarantena (ri-registro con nuovo secret o
    // disattivazione MFA da altra sessione), la sessione non ha più motivo
    // di esistere — hard-expire immediato sulle route panel (la guardia
    // della route step-up stessa è del mount della pagina) (#174).
    //
    // Driver DATABASE per pinnare la distruzione della riga: il cookie
    // cifrato porta l'id della riga alla richiesta, come il browser
    // (con array l'handler non tocca la tabella SQL).
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());
    $this->withCookie((string) config('session.cookie'), $sessionId);

    $mutateUser($user, $provider);

    travelTo($quarantineAt->copy()->addMinutes(5));

    // Le route panel (e gli update Livewire persistenti) muoiono dal
    // middleware. La route step-up stessa è una custom route SENZA
    // authMiddleware: la sua guardia è del mount della pagina (test dedicato).
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();
})->with([
    'ri-registro con nuovo secret' => [function (User $user, PawDeskAppAuthentication $provider): void {
        $provider->saveSecret($user, $provider->generateSecret());
    }],
    'disattivazione MFA' => [function (User $user, PawDeskAppAuthentication $provider): void {
        $provider->saveSecret($user, null);
    }],
]);

test('session without mfa keeps the hard cap at 12 hours with no quarantine', function () {
    // L'incentivo coerente a iscrivere la MFA: senza il fattore forte la
    // quarantena non esiste — a 12h logout diretto, nessuno stamp (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    travelTo($loginAt->copy()->addHours(12));

    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();

    // La nuova sessione anonima non porta traccia di quarantena.
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBeNull();
});

test('malformed quarantine stamp fails closed', function (mixed $stamp) {
    // Stamp di quarantena manomesso o malformato: fail-closed come per
    // auth_started_at — nessun privilegio da dati inaffidabili (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $stamp,
    ]);

    travelTo($quarantineAt);

    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
})->with([
    'string timestamp' => ['1764748800'],
    'float timestamp' => [1764748800.0],
    'boolean true' => [true],
    'zero' => [0],
    'negative' => [-10],
    'beyond clock skew in the future' => [
        Carbon::create(2026, 12, 3, 8, 0, 0)->addHours(72)->timestamp + EnforceSessionLifetime::MAX_CLOCK_SKEW_SECONDS + 1,
    ],
]);

test('voluntary logout works in quarantine without the step-up redirect', function () {
    // POST /logout resta l'unica via d'uscita oltre alla step-up: il
    // volontario non deve vedere la pagina di rinnovo (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    post('/logout')
        ->assertRedirect('/login')
        ->assertSessionMissing('danger');

    assertGuest();
});

test('the step-up page renders the otp challenge for a quarantined session', function () {
    // La route della step-up è una custom route del pannello SENZA
    // authMiddleware (review laravel-specialist 03/12/2026, m3 — il
    // middleware non la vede mai sui GET pieni): raggiungibile in
    // quarantena e con la challenge OTP segmentata già collaudata (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    get('/auth/session-step-up')
        ->assertOk()
        ->assertSee('Rinnova la sessione')
        ->assertSee('Codice della tua app authenticator');
});

test('a valid code refreshes the cap from the verification and returns to the intended url', function () {
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);
    $verificationAt = $quarantineAt->copy()->addMinutes(5);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
        // Il lavoro in corso memorizzato dal middleware all'ingresso in
        // quarantena.
        'url.intended' => url("/{$tenant->slug}/customers"),
    ]);

    travelTo($verificationAt);

    $code = $provider->getCurrentCode($user);

    Livewire::test(SessionStepUp::class)
        ->set('data.app.digits', mb_str_split($code))
        ->call('submit')
        ->assertRedirect(url("/{$tenant->slug}/customers"));

    assertAuthenticatedAs($user);

    // Il nuovo window di 72h parte dalla VERIFICA, non dal login: la
    // scadenza successiva è verificazione+72h (pin di comportamento, non
    // solo dello stamp).
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBe($verificationAt->timestamp)
        ->and(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBeNull();

    // I get successivi usano lo stato di sessione prodotto da submit (nessun
    // rewrite): submit deve PRESERVARE il privilegio MFA e l'autenticazione
    // (review test-automator 03/12/2026, m2 — il rewrite mascherava una
    // regression su submit).
    travelTo($verificationAt->copy()->addHours(72)->subSecond());
    get("/{$tenant->slug}")->assertOk();

    travelTo($verificationAt->copy()->addHours(72));
    get("/{$tenant->slug}")->assertRedirect('/auth/session-step-up');
});

test('a recovery code refreshes the cap the same way', function () {
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);
    $verificationAt = $quarantineAt->copy()->addMinutes(5);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'codes' => $codes] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
        'url.intended' => url("/{$tenant->slug}/customers"),
    ]);

    travelTo($verificationAt);

    Livewire::test(SessionStepUp::class)
        ->set('data.app.useRecoveryCode', true)
        ->set('data.app.recoveryCode', $codes[0])
        ->call('submit')
        ->assertRedirect(url("/{$tenant->slug}/customers"));

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBe($verificationAt->timestamp)
        ->and(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBeNull();
});

test('an invalid recovery code keeps the session quarantined and reports the error', function () {
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    $component = Livewire::test(SessionStepUp::class)
        ->set('data.app.useRecoveryCode', true)
        ->set('data.app.recoveryCode', 'codice-inesistente')
        ->call('submit');

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($quarantineAt->timestamp);

    $component->assertHasErrors(['data.app.recoveryCode']);
});

test('without url.intended the renewal redirects to the panel default', function () {
    // Il fallback di redirect()->intended(): ingresso in quarantena avvenuto
    // su un update Livewire (nessun url.intended scritto) — dopo il rinnovo
    // l'utente atterra sul pannello, mai su un endpoint rotto (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    $code = $provider->getCurrentCode($user);

    Livewire::test(SessionStepUp::class)
        ->set('data.app.digits', mb_str_split($code))
        ->call('submit')
        ->assertRedirect(Filament::getUrl());

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBeNull();
});

test('an invalid code keeps the session quarantined and reports the error', function () {
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    $component = Livewire::test(SessionStepUp::class)
        ->set('data.app.digits', ['0', '0', '0', '0', '0', '0'])
        ->call('submit');

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($quarantineAt->timestamp);

    // Messaggio d'errore nel bag del form (stessa semantica della challenge
    // magic link: fallimento NON silenzioso).
    $component->assertHasErrors(['data.app.digits.0']);
});

test('re-enrolling mfa during quarantine rejects codes from the new secret and hard-expires', function () {
    // Il binding del privilegio vale anche per il rinnovo: il ri-registro
    // dell'authenticator a sessione aperta non rinnova la quarantena — il
    // codice del NUOVO secret non viene mai accettato e la sessione muore
    // (hard-expire, come per il middleware) (#174).
    //
    // Il mount avviene PRIMA della mutazione (review test-automator
    // 03/12/2026, M1): il componente Livewire non si ri-monta tra mount e
    // submit, quindi la guardia di submit deve esercitarsi DOPO — il
    // contrario maschererebbe la guardia col fallimento del mount.
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());
    $this->withCookie((string) config('session.cookie'), $sessionId);

    travelTo($quarantineAt->copy()->addMinutes(5));

    // Mount con quarantena VALIDA: la pagina si apre.
    $component = Livewire::test(SessionStepUp::class);

    assertAuthenticatedAs($user);

    // Ri-registro DOPO il mount, con codice del nuovo secret valido.
    $provider->saveSecret($user, $provider->generateSecret());
    $newCode = $provider->getCurrentCode($user);

    $component
        ->set('data.app.digits', mb_str_split($newCode))
        ->call('submit');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();
});

test('ttl expiring after the mount hard-expires at submit time', function () {
    // La pagina RESTA APERTA oltre il TTL: il submit non deve rinnovare
    // nulla perché il componente non si ri-monta — la guardia ripetuta in
    // submit è ciò che impedisce il rinnovo tardivo (review test-automator
    // 03/12/2026, M1: la rimozione di guardQuarantine() da submit era un
    // mutant sopravvissuto) (#174).
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());
    $this->withCookie((string) config('session.cookie'), $sessionId);

    travelTo($quarantineAt->copy()->addMinutes(5));

    // Mount con quarantena ancora valida.
    $component = Livewire::test(SessionStepUp::class);

    assertAuthenticatedAs($user);

    // L'utente inserisce il codice PRIMA che il TTL scada, e lo sottomette
    // DOPO: il codice è valido ma la quarantena no più.
    $code = $provider->getCurrentCode($user);

    travelTo($quarantineAt->copy()->addSeconds(EnforceSessionLifetime::QUARANTINE_TTL_SECONDS));

    $component
        ->set('data.app.digits', mb_str_split($code))
        ->call('submit');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();
});

test('malformed quarantine stamp fails closed on the page itself', function (mixed $stamp) {
    // La route step-up non passa dal middleware (custom route senza
    // authMiddleware): la validazione dello stamp nella guardia della
    // pagina è AUTONOMA — uno stamp nel futuro renderebbe now-quarantinedAt
    // negativo e renderebbe il TTL inefficace lì (review test-automator
    // 03/12/2026, M2: mutant sopravvissuto) (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $stamp,
    ]);

    travelTo($quarantineAt);

    get('/auth/session-step-up')->assertRedirect('/login');

    assertGuest();
})->with([
    'string timestamp' => ['1764748800'],
    'float timestamp' => [1764748800.0],
    'boolean true' => [true],
    'zero' => [0],
    'negative' => [-10],
    'beyond clock skew in the future' => [
        Carbon::create(2026, 12, 3, 8, 0, 0)->addHours(72)->timestamp + EnforceSessionLifetime::MAX_CLOCK_SKEW_SECONDS + 1,
    ],
]);

test('expired quarantine ttl hard-expires from the page itself', function () {
    // I GET pieni della route step-up NON passano dal middleware (custom
    // route senza authMiddleware): il TTL è guardato anche QUI (#174).
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());
    $this->withCookie((string) config('session.cookie'), $sessionId);

    travelTo($quarantineAt->copy()->addSeconds(EnforceSessionLifetime::QUARANTINE_TTL_SECONDS));

    get('/auth/session-step-up')->assertRedirect('/login');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();

    get('/login')
        ->assertOk()
        ->assertSee('La tua sessione è scaduta. Effettua nuovamente l\'accesso.');
});

test('the step-up page redirects guests to login and live sessions to the panel', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    // Guest: al login.
    get('/auth/session-step-up')->assertRedirect('/login');

    // Autenticato NON in quarantena: al pannello, non vedrà mai questa pagina.
    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => now()->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    get('/auth/session-step-up')->assertRedirect(Filament::getUrl());

    assertAuthenticatedAs($user);
});

test('losing the mfa privilege hard-expires from the step-up page mount', function () {
    // La route step-up non passa dal middleware sui GET pieni: la guardia
    // del privilegio perso vive anche nel mount della pagina (#174).
    config(['session.driver' => 'database']);

    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    $sessionId = createSessionRowFor($user, session()->getId());
    $this->withCookie((string) config('session.cookie'), $sessionId);

    $provider->saveSecret($user, $provider->generateSecret());

    travelTo($quarantineAt->copy()->addMinutes(5));

    get('/auth/session-step-up')->assertRedirect('/login');

    assertGuest();
    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();
});

test('exhausting the rate limiter hard-expires the session immediately', function () {
    // L'esaurimento del limiter NON attende il TTL: la quarantena muore al
    // colpo (pattern #159 con esito più aggressivo) (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    bootFilamentPanel($tenant);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(5));

    $component = Livewire::test(SessionStepUp::class);

    foreach (range(1, 5) as $attempt) {
        $component->set('data.app.digits', ['0', '0', '0', '0', '0', '0'])
            ->call('submit');

        assertAuthenticatedAs($user);
    }

    // Il 6° tentativo trippa il limiter: hard-expire immediato, al login.
    $component->set('data.app.digits', ['0', '0', '0', '0', '0', '0'])
        ->call('submit')
        ->assertRedirect('/login');

    assertGuest();
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBeNull();
});

test('livewire updates of the step-up page stay usable in quarantine', function () {
    // La route step-up è una custom route SENZA authMiddleware: non porta
    // il persistent middleware (questo appartiene solo alle route
    // autenticate del pannello), quindi i suoi update Livewire NON passano
    // dal gate di quarantena — né tantomeno dall'esenzione routeIs. Il pin
    // serve a garantire che la pagina RESTI utilizzabile durante il typing
    // del codice: 200, quarantena intatta, nessun 500 (debug 03/12/2026,
    // probe con nome route errato).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt);

    // Il render HTTP pieno porta lo snapshot del componente Livewire:
    // è esattamente il payload del prossimo POST update (canale reale).
    $html = get('/auth/session-step-up')
        ->assertOk()
        ->getContent();

    $snapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

    expect($snapshot)->toBeArray();

    travelTo($quarantineAt->copy()->addMinutes(1));

    $response = $this->postJson(EndpointResolver::updatePath(), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => [],
            'calls' => [],
        ]],
    ], ['X-Livewire' => '1']);

    expect($response->getStatusCode())->toBe(200);

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($quarantineAt->timestamp);
});

test('livewire updates of panel routes in quarantine redirect to the step-up page', function () {
    // Il gate copre anche il canale Livewire: un update persistente su una
    // route panel autenticata con sessione in quarantena viene interrotto
    // dalla 302 verso la step-up (canale reale: HttpResponseException di
    // Utils::applyMiddleware, template del pin di scadenza #158) (#174).
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $quarantineAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    $customer = Customer::factory()->for($tenant)->create();

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    // Snapshot REGISTRATO PRIMA della quarantena (il browser conserva il
    // componente aperto): sessione senza stamp, prima del cap.
    travelTo($loginAt->copy()->addHours(71)->addMinutes(59));

    $html = $this->get("/{$tenant->slug}/customers/{$customer->id}/edit")
        ->assertOk()
        ->getContent();

    $snapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

    expect($snapshot)->toBeArray();

    // Ingresso in quarantena (come lo scriverebbe il middleware al cap) e
    // un update Livewire successivo: lo snapshot vecchio viene ancora
    // inviato dal browser reale.
    withSession([
        ...mfaSessionFor($user, $loginAt),
        EnforceSessionLifetime::QUARANTINED_AT_KEY => $quarantineAt->timestamp,
    ]);

    travelTo($quarantineAt->copy()->addMinutes(1));

    $response = $this->postJson(EndpointResolver::updatePath(), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => [],
            'calls' => [],
        ]],
    ], ['X-Livewire' => '1']);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe(url('/auth/session-step-up'));

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::QUARANTINED_AT_KEY))->toBe($quarantineAt->timestamp);
});

test('quarantine entry on a livewire update does not pollute url.intended', function () {
    // Il ramo X-Livewire dell'INGRESSO in quarantena (review laravel-
    // specialist 03/12/2026, I3): su un update persistent il fullUrl sarebbe
    // l'endpoint update con la sua query — come url.intended non va scritto,
    // il rinnovo con codice valido rimanda al default (pannello) invece che
    // a un endpoint rotto.
    $loginAt = Carbon::create(2026, 12, 3, 8, 0, 0);
    $capAt = $loginAt->copy()->addHours(72);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    $customer = Customer::factory()->for($tenant)->create();

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    // Snapshot PRIMA del cap (sessione senza stamp di quarantena).
    travelTo($loginAt->copy()->addHours(71)->addMinutes(59));

    $html = $this->get("/{$tenant->slug}/customers/{$customer->id}/edit")
        ->assertOk()
        ->getContent();

    $snapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

    expect($snapshot)->toBeArray();

    // Oltre il cap: l'INGRESSO in quarantena avviene SULL'UPDATE.
    travelTo($capAt);

    $response = $this->postJson(EndpointResolver::updatePath(), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => [],
            'calls' => [],
        ]],
    ], ['X-Livewire' => '1']);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe(url('/auth/session-step-up'));

    assertAuthenticatedAs($user);

    // NESSUN url.intended scritto: il submit della step-up rimanderebbe al
    // default (pannello), mai a /livewire/... con la query sporca.
    expect(session('url.intended'))->toBeNull();
});
