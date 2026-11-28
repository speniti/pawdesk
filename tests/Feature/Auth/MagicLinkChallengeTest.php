<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\MagicLinkConfirmation;
use App\Models\User;
use App\Services\MagicLinkService;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;

/**
 * @return array{user: User, provider: PawDeskAppAuthentication, codes: array<string>}
 */
function challengeUser(array $attributes = []): array
{
    $provider = PawDeskAppAuthentication::make();
    $user = User::factory()->create($attributes);

    $provider->saveSecret($user, $provider->generateSecret());

    $codes = $provider->generateRecoveryCodes();
    $provider->saveRecoveryCodes($user, $codes);

    return ['user' => $user, 'provider' => $provider, 'codes' => $codes];
}

function issueToken(User $user): string
{
    return (string) str(app(MagicLinkService::class)->issueLink($user))->after('/auth/magic-link/');
}

test('a user with mfa sees the challenge instead of being logged in', function () {
    ['user' => $user, 'provider' => $provider] = challengeUser();
    $token = issueToken($user);

    $component = Livewire::test(MagicLinkConfirmation::class, ['token' => $token])
        ->call('confirm');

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

    // Secondo accesso con LO STESSO codice: rifiutato per anti-replay.
    $secondToken = issueToken($user);
    Livewire::test(MagicLinkConfirmation::class, ['token' => $secondToken])
        ->call('confirm')
        ->set('data.app.code', $provider->getCurrentCode($user))
        ->call('submitChallenge');

    assertGuest();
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
        ->assertRedirect();

    assertGuest();
});
