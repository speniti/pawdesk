<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\MagicLinkConfirmation;
use App\Models\User;
use App\Services\MagicLinkService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;

test('a user with mfa sees the challenge directly at mount instead of a confirm page', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    // Regressione del bug browser (#76): il render HTTP pieno DEVE mostrare
    // la challenge AL MOUNT — niente pagina "Conferma l'accesso" per gli
    // utenti MFA (il morph Livewire non regge la transizione in-place tra i
    // due rami e lascia il contenuto vecchio). Locale fissato prima del
    // render per determinismo (CI usa .env.example).
    app()->setLocale('it');

    get('/auth/magic-link/'.$token)
        ->assertOk()
        ->assertSee('Verifica in due passaggi')
        ->assertSee('Codice della tua app authenticator');

    assertGuest();

    // Il token NON è consumato dalla semplice apertura della challenge (#76).
    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->assertSee('Codice della tua app authenticator');

    $instance = $component->instance();

    assert($instance instanceof MagicLinkConfirmation);

    expect(app(MagicLinkService::class)->isValid($token))->toBeTrue()
        ->and($instance->challengeIdentity)->not->toBeNull();
});

test('a valid code completes the login and regenerates the session', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    $before = session()->getId();

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge');

    assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($before)
        ->and(app(MagicLinkService::class)->isValid($token))->toBeFalse()
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
});

test('the same timestep cannot be replayed on a second challenge', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();

    // Tempo congelato: entrambi i getCurrentCode cadono DETERMINISTICAMENTE
    // nello stesso timestep da 30 secondi — il test non dipende più dal
    // confine timestep attraversato durante l'esecuzione (#15, #76).
    Carbon::setTestNow(Carbon::now());

    // Primo accesso: il timestep del codice viene accettato e registrato.
    $firstToken = issueToken($user);
    Livewire::test(MagicLinkConfirmation::class, ['token' => $firstToken])
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge');
    assertAuthenticatedAs($user);
    // Il primo accesso ha autenticato nella stessa sessione di test: serve
    // logout esplicito (idioma MagicLinkTest), altrimenti assertGuest() vede
    // l'utente ancora autenticato indipendentemente dall'esito della challenge.
    auth()->logout();

    // Secondo accesso con LO STESSO codice (stesso timestep): rifiutato per anti-replay.
    $secondToken = issueToken($user);
    Livewire::test(MagicLinkConfirmation::class, ['token' => $secondToken])
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge');

    assertGuest();

    // Ripristino dell'orologio reale: nessuna fuoriuscita dal test (pattern
    // RevenueChartTest: setTestNow() senza argomenti in coda al test).
    Carbon::setTestNow();
});

test('a recovery code completes the challenge and is burned', function () {
    ['user' => $user, 'codes' => $codes, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->set('data.app.useRecoveryCode', true)
        ->set('data.app.recoveryCode', $codes[0])
        ->call('submitChallenge');

    assertAuthenticatedAs($user);
    expect($provider->verifyRecoveryCode($codes[0], $user))->toBeFalse();
});

test('five failures invalidate the challenge and keep the token intact', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    $log = Log::spy();

    // L'identity è già impostata dal mount: la challenge è il primo render.
    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token]);

    foreach (range(1, 5) as $attempt) {
        $component
            ->set('data.app.code', '000000')
            ->call('submitChallenge');
    }

    assertGuest();

    $instance = $component->instance();

    assert($instance instanceof MagicLinkConfirmation);

    expect($instance->challengeIdentity)->toBeNull()
        // Il token resta valido: l'utente legittimo ricarica la pagina e riparte.
        ->and(app(MagicLinkService::class)->isValid($token))->toBeTrue();

    $log->shouldHaveReceived('warning')->atLeast()->once();
});

test('submitting a challenge without identity redirects to login', function () {
    // Utente SENZA MFA: il mount non imposta nessuna identity; un submit
    // diretto (payload manomesso) trova challengeUser() null → fail-closed.
    $user = User::factory()->create();
    $token = issueToken($user);

    Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('submitChallenge')
        ->assertRedirect();

    assertGuest();
    expect(app(MagicLinkService::class)->isValid($token))->toBeTrue();
});

test('an expired token mid-challenge redirects to login without login', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token]);

    $this->travel(16)->minutes();

    $component
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge')
        ->assertRedirect()
        // Il redirect passa da redirectUnknownToken(): notifica Filament
        // (macro vendor assertNotified, match sul title) col messaggio neutro
        // che non rivela se il link è scaduto o già usato (#16, #76).
        ->assertNotified('Link non valido o scaduto. Richiedine uno nuovo.')
        // Il messaggio viaggia ANCHE come flash di sessione: il ponte
        // Login::getSubheading lo renderizza nell'HTML statico del primo
        // render di /login, dove la notifica Filament (browser-event) può
        // morire prima che il JS sia caricato (review laravel-specialist
        // 30/11/2026, #76 — stesso pattern del mount()).
        ->assertSessionHas('danger', 'Link non valido o scaduto. Richiedine uno nuovo.');

    assertGuest();
});

test('an identity carrying a foreign token cannot complete the challenge', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);
    $otherToken = issueToken($user); // token estraneo, stesso utente

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token]);

    $instance = $component->instance();

    assert($instance instanceof MagicLinkConfirmation);

    expect($instance->challengeIdentity)->not->toBeNull();

    // Replay dell'identità (token A cifrato dentro) su una pagina che porta
    // un token estraneo B: la riverifica del token in challengeUser() deve
    // chiudere la challenge (fail-closed) senza autenticare e senza consumare
    // NESSUNO dei due token. La proprietà token NON è Locked, come nel
    // snapshot Livewire reale; l'identitàLocked non è pilotabile dal client
    // — per questo il divergence si crea sul lato token di pagina (#13, #76).
    $component
        ->set('token', $otherToken)
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge')
        ->assertRedirect();

    assertGuest();
    expect(app(MagicLinkService::class)->isValid($token))->toBeTrue()
        ->and(app(MagicLinkService::class)->isValid($otherToken))->toBeTrue();
});
