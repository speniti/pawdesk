<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\MagicLinkConfirmation;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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

/**
 * @return array<string, mixed>
 */
function mfaSessionFor(User $user, Carbon $loginAt): array
{
    $secret = $user->getAppAuthenticationSecret();
    assert(is_string($secret) && $secret !== '');

    return [
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => true,
        EnforceSessionLifetime::MFA_SECRET_HASH_KEY => hash('sha256', $secret),
    ];
}

test('magic link login without mfa stamps auth_started_at and auth_mfa_verified false', function () {
    $loginAt = Carbon::create(2026, 12, 2, 10, 0, 0);
    travelTo($loginAt);

    $user = User::factory()->admin()->create();
    $token = issueToken($user);

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm');

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBe($loginAt->timestamp)
        ->and(session(EnforceSessionLifetime::MFA_VERIFIED_KEY))->toBeFalse()
        ->and(session(EnforceSessionLifetime::MFA_SECRET_HASH_KEY))->toBeNull();
});

test('magic link login with mfa totp stamps auth_started_at, auth_mfa_verified true, and secret hash', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $code = $provider->getCurrentCode($user);

    $loginAt = Carbon::create(2026, 12, 2, 10, 0, 0);
    travelTo($loginAt);

    $token = issueToken($user);

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->set('data.app.digits', mb_str_split($code))
        ->call('submitChallenge');

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBe($loginAt->timestamp)
        ->and(session(EnforceSessionLifetime::MFA_VERIFIED_KEY))->toBeTrue()
        ->and(session(EnforceSessionLifetime::MFA_SECRET_HASH_KEY))
        ->toBe(hash('sha256', (string) $user->fresh()->getAppAuthenticationSecret()));
});

test('magic link login with mfa recovery code stamps auth_mfa_verified true and secret hash', function () {
    ['user' => $user, 'codes' => $codes] = challengeUser();

    $loginAt = Carbon::create(2026, 12, 2, 10, 0, 0);
    travelTo($loginAt);

    $token = issueToken($user);

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->set('data.app.useRecoveryCode', true)
        ->set('data.app.recoveryCode', $codes[0])
        ->call('submitChallenge');

    assertAuthenticatedAs($user);
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBe($loginAt->timestamp)
        ->and(session(EnforceSessionLifetime::MFA_VERIFIED_KEY))->toBeTrue()
        ->and(session(EnforceSessionLifetime::MFA_SECRET_HASH_KEY))
        ->toBe(hash('sha256', (string) $user->fresh()->getAppAuthenticationSecret()));
});

test('session without mfa stays active before 12 hours and expires at 12 hours', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    travelTo($loginAt->copy()->addHours(12)->subSecond());
    get("/{$tenant->slug}")->assertOk();
    assertAuthenticatedAs($user);

    $csrfBefore = session()->token();

    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
    // Nota: il confronto dell'ID sessione NON è un'asserzione utile qui — i
    // feature test non restituiscono il cookie, quindi Laravel rigenera
    // l'ID a ogni richiesta comunque (review test-automator 03/12/2026).
    // invalidate() è pinnato dallo stamp assente nella nuova sessione.
    expect(session(EnforceSessionLifetime::STARTED_AT_KEY))->toBeNull()
        ->and(session()->token())->not->toBe($csrfBefore);

    get('/login')
        ->assertOk()
        ->assertSee('La tua sessione è scaduta. Effettua nuovamente l\'accesso.');
});

test('session with mfa survives active use past 12 hours and expires at 72 hours', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser(['role' => UserRole::Admin]);
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    // Periodic activity extends Laravel's idle window, never the absolute
    // cap. Gli intervalli restano sotto la finestra di inattività prod
    // (SESSION_LIFETIME=1440): l'attività periodica a 12h/36h modella un
    // utente realmente attivo (review test-automator 03/12/2026, M2).
    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertOk();

    travelTo($loginAt->copy()->addHours(24)->subMinute());
    get("/{$tenant->slug}")->assertOk();

    travelTo($loginAt->copy()->addHours(36));
    get("/{$tenant->slug}")->assertOk();

    travelTo($loginAt->copy()->addHours(48)->subMinute());
    get("/{$tenant->slug}")->assertOk();

    travelTo($loginAt->copy()->addHours(72)->subSecond());
    get("/{$tenant->slug}")->assertOk();
    assertAuthenticatedAs($user);

    travelTo($loginAt->copy()->addHours(72));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();

    get('/login')
        ->assertOk()
        ->assertSee('La tua sessione è scaduta. Effettua nuovamente l\'accesso.');
});

test('disabling mfa mid-session drops the absolute cap from 72 hours to 12 hours', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    // User disables MFA while the session is still open.
    $provider->saveSecret($user, null);

    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
});

test('disabling and re-enabling mfa mid-session with a new secret does not restore the 72-hour cap', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession(mfaSessionFor($user, $loginAt));

    // Disabling (or resetting via CLI) and enrolling a brand-new secret inside
    // an existing session must not inherit the prior challenge's 72h privilege.
    $provider->saveSecret($user, null);
    $provider->saveSecret($user, $provider->generateSecret());

    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
});

test('enabling mfa mid-session does not extend a non-mfa session beyond 12 hours', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    // User enables MFA mid-session without having verified it at login.
    $provider = PawDeskAppAuthentication::make();
    $provider->saveSecret($user, $provider->generateSecret());

    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
});

test('non-boolean truthy auth_mfa_verified values do not grant 72 hours', function (mixed $flag) {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser();
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => $flag,
        EnforceSessionLifetime::MFA_SECRET_HASH_KEY => hash('sha256', (string) $user->getAppAuthenticationSecret()),
    ]);

    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
})->with([
    'int 1' => [1],
    'string "true"' => ['true'],
    'string "1"' => ['1'],
]);

test('privileged mfa session requires both the verified flag and the matching secret hash', function (mixed $hash) {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    ['user' => $user] = challengeUser();
    $user->tenants()->attach($tenant);

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => true,
        EnforceSessionLifetime::MFA_SECRET_HASH_KEY => $hash,
    ]);

    // Flag verificato ma hash mancante/manomesso: il privilegio 72h non è
    // riconosciuto, il tetto resta 12h (review test-automator 03/12/2026).
    travelTo($loginAt->copy()->addHours(12));
    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
})->with([
    'missing hash' => ['__MISSING__'],
    'null hash' => [null],
    'garbage hash' => [str_repeat('a', 64)],
    'tampered hash of wrong secret' => [hash('sha256', 'totally-different-secret')],
]);

test('missing, malformed, non-positive, or future auth_started_at fails closed', function (mixed $startedAt) {
    $now = Carbon::create(2026, 12, 2, 10, 0, 0);
    travelTo($now);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);

    if ($startedAt !== '__MISSING__') {
        withSession([
            EnforceSessionLifetime::STARTED_AT_KEY => $startedAt,
        ]);
    }

    get("/{$tenant->slug}")->assertRedirect('/login');

    assertGuest();
})->with([
    'missing' => ['__MISSING__'],
    'string timestamp' => ['1764669600'],
    'float timestamp' => [1764669600.0],
    'boolean true' => [true],
    'zero' => [0],
    'negative' => [-10],
    'beyond clock skew tolerance' => [Carbon::create(2026, 12, 2, 10, 0, 0)->timestamp + EnforceSessionLifetime::MAX_CLOCK_SKEW_SECONDS + 1],
    'PHP_INT_MAX' => [PHP_INT_MAX],
]);

test('auth_started_at within clock skew tolerance is accepted', function (int $offsetSeconds) {
    $now = Carbon::create(2026, 12, 2, 10, 0, 0);
    travelTo($now);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $now->timestamp + $offsetSeconds,
    ]);

    // Il margine di skew inclusivo (<= +60s) è accettato: una regressione
    // da > a >= nel confronto farebbe fallire questi casi (review
    // test-automator 03/12/2026, I4).
    get("/{$tenant->slug}")->assertOk();

    assertAuthenticatedAs($user);
})->with([
    'exactly at skew tolerance (+60s)' => [EnforceSessionLifetime::MAX_CLOCK_SKEW_SECONDS],
    'within skew tolerance (+30s)' => [30],
    'not in the future' => [0],
]);

test('enforce session lifetime middleware sorts before substitute bindings and serving filament event', function () {
    $route = app('router')->getRoutes()->getByName('filament.pawdesk.auth.logout')
        ?? throw new LogicException('Route filament.pawdesk.auth.logout non trovata');

    // Stessa risoluzione del kernel: gatherRouteMiddleware + SortedMiddleware
    // sulla priority map, che colloca il marker AuthenticatesSessions (il
    // nostro middleware) tra Authenticate e SubstituteBindings.
    $priorityRef = new ReflectionProperty(Illuminate\Foundation\Http\Kernel::class, 'middlewarePriority');
    $priorityRef->setAccessible(true);
    $priority = $priorityRef->getValue(app(Illuminate\Contracts\Http\Kernel::class));

    $resolved = collect(new SortedMiddleware($priority, $route->gatherMiddleware()))
        ->map(fn (string $middleware): string => str_contains($middleware, ':')
            ? Str::before($middleware, ':')
            : $middleware);

    $authenticateIndex = $resolved->search(FilamentAuthenticate::class);
    $enforceIndex = $resolved->search(EnforceSessionLifetime::class);
    $bindingsIndex = $resolved->search(SubstituteBindings::class);
    $servingIndex = $resolved->search(DispatchServingFilamentEvent::class);

    expect($authenticateIndex)->not->toBeFalse()
        ->and($enforceIndex)->not->toBeFalse()
        ->and($bindingsIndex)->not->toBeFalse()
        ->and($servingIndex)->not->toBeFalse()
        ->and($enforceIndex)->toBeLessThan($bindingsIndex)
        ->and($enforceIndex)->toBeLessThan($servingIndex)
        ->and($enforceIndex)->toBeGreaterThan($authenticateIndex);
});

test('voluntary logout on an expired session goes through without the expiry banner', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    // Sessione senza MFA: per il test del logout volontario basta lo stamp,
    // il secret MFA non è coinvolto.
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    travelTo($loginAt->copy()->addHours(80));

    // Logout volontario: la route logout è esente dal tetto, così l'utente
    // non riceve il banner "sessione scaduta" per un'azione intenzionale.
    post('/logout')
        ->assertRedirect('/login')
        ->assertSessionMissing('danger');

    assertGuest();
});

test('session expiry on a livewire ajax update preserves the danger flash for the visible login redirect', function () {
    $loginAt = Carbon::create(2026, 12, 2, 8, 0, 0);
    travelTo($loginAt);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);

    // Prima della scadenza il client Livewire registra path/method/origin/
    // route nello snapshot del componente: è ciò che PersistentMiddleware
    // riceve e verifica nell'update successivo (identico al browser).
    $customer = Customer::factory()->for($tenant)->create();
    withSession([
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => false,
    ]);

    // Il render HTTP pieno della pagina Filament porta lo snapshot del
    // componente Livewire nell'attributo wire:snapshot: è ESATTAMENTE il
    // payload che il browser invia nel prossimo POST /livewire-*/update
    // (PersistentMiddleware ne legge memo.path/origin/route).
    $html = $this->get("/{$tenant->slug}/customers/{$customer->id}/edit")
        ->assertOk()
        ->getContent();
    $snapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');
    expect($snapshot)->toBeArray();

    travelTo($loginAt->copy()->addHours(12));

    // POST /livewire-*/update con sessione scaduta: il persistent middleware
    // interrompe il componente con il 302 verso /login prima dell'idratazione.
    // Canale reale (middleware attivi): PersistentMiddleware solleva
    // HttpResponseException con la redirect come fa Utils::applyMiddleware.
    // Il path dell'endpoint è derivato da APP_KEY (EndpointResolver): hard-
    // codarlo romperebbe il test su CI/altre macchine (review test-automator
    // 03/12/2026, C1). Il client Livewire invia SEMPRE Content-Type:
    // application/json oltre a X-Livewire (RequireLivewireHeaders, altrimenti 404).
    //
    // La coppia 302+/login+guest è incondizionata: sull'update Livewire solo
    // expireSession() produce quel redirect, e assertGuest() pinnala il
    // logout effettivo — una regressione che toglierebbe il middleware dal
    // persistent stack lascia l'update 200 con utente autenticato (review
    // test-automator 03/12/2026, I1; l'eccezione NON viaggia attaccata alla
    // response: finalizeRenderedResponse non chiama withException su questo
    // percorso, verificato su vendor).
    $response = $this->postJson(EndpointResolver::updatePath(), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => [],
            'calls' => [],
        ],
        ],
    ], ['X-Livewire' => '1']);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe(url('/login'));

    assertGuest();

    // Il fetch() del client Livewire segue il redirect IN BACKGROUND con
    // X-Livewire: quel GET NON deve consumare il flash 'danger' grazie al
    // session()->keep(['danger']) di Login::mount() (review laravel-specialist).
    // Noto limite: in-process lo Store condivide lo stato, quindi il test
    // pinnala la meccanica del keep, non la persistenza del flash sul client
    // reale (review test-automator 03/12/2026, I3 — verifica browser manuale
    // consigliata al primo deploy).
    $this->withHeaders(['X-Livewire' => '1'])->get('/login')->assertOk();

    // La navigazione visibile window.location.href arriva senza header e
    // trova il messaggio di scadenza.
    $this->get('/login')
        ->assertOk()
        ->assertSee('La tua sessione è scaduta. Effettua nuovamente l\'accesso.');
});

test('enforce session lifetime middleware is registered after Authenticate and persisted for livewire', function () {
    $panel = Filament::getDefaultPanel();
    $authMiddleware = $panel->getAuthMiddleware();

    $authenticateIndex = array_search(FilamentAuthenticate::class, $authMiddleware, true);
    $enforceIndex = array_search(EnforceSessionLifetime::class, $authMiddleware, true);

    expect($authenticateIndex)->toBeInt()
        ->and($enforceIndex)->toBeInt()
        ->and($enforceIndex)->toBeGreaterThan($authenticateIndex)
        ->and(Livewire::getPersistentMiddleware())->toContain(EnforceSessionLifetime::class);
});
