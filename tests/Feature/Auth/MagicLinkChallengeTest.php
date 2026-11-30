<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\MagicLinkConfirmation;
use App\Services\MagicLinkService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;

test('a user with mfa sees the challenge instead of being logged in', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    // Pin del vocabolario dell'app: l'override lang del vendor usa
    // "app authenticator" (come nelle modali), non "app di autenticazione"
    // — così la challenge parla la stessa lingua del resto del flusso (#76).
    // Locale impostato PRIMA del render: l'HTML della challenge viene
    // prodotto dentro call('confirm'), quindi il locale va fissato prima
    // per essere deterministico in qualunque ambiente (CI usa .env.example).
    app()->setLocale('it');

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm')
        ->assertSee('Codice della tua app authenticator');

    assertGuest();
    // Il token NON è consumato dalla semplice apertura della challenge (#76).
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
        ->call('confirm')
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
        ->call('confirm')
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
        ->call('confirm')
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
        ->call('confirm')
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

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm');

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
    ['user' => $user] = challengeUser();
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

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm');

    $this->travel(16)->minutes();

    $component
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge')
        ->assertRedirect()
        // Il redirect passa da redirectUnknownToken(): notifica Filament
        // (macro vendor assertNotified, match sul title) col messaggio neutro
        // che non rivela se il link è scaduto o già usato (#16, #76).
        ->assertNotified('Link non valido o scaduto. Richiedine uno nuovo.');

    assertGuest();
});

test('an identity carrying a foreign token cannot complete the challenge', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);
    $otherToken = issueToken($user); // token estraneo, stesso utente

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm');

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
