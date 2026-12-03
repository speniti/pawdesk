<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);
});

test('mfa can be disabled with the current code', function () {
    ['provider' => $provider] = mfaCodesFor($this->admin);
    $code = $provider->getCurrentCode($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountDisableAction($component);
    mfaSetDisableCode($component, $code);

    $component->callMountedAction();

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    expect($fresh->app_authentication_secret)->toBeNull()
        ->and($fresh->app_authentication_recovery_codes)->toBeNull();
});

test('disabling is rejected with an invalid code', function () {
    mfaCodesFor($this->admin);

    // Righe di sessione reali (review test-automator 03/12/2026, m3): un
    // disable RESPINTO non deve revocare nulla.
    createSessionRowFor($this->admin, 'sess-rimane-1');
    createSessionRowFor($this->admin, 'sess-rimane-2');

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountDisableAction($component);
    mfaSetDisableCode($component, '000000');

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    // L'intento di assertHasActionErrors del brief: il mount in-memory
    // solleva la ValidationException con lo state path del campo code.
    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])->toContain('Il codice non è valido. Riprova.');

    expect($this->admin->fresh()->app_authentication_secret)->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $this->admin->getKey())->count())->toBe(2);
});

test('mfa can be disabled with a recovery code', function () {
    ['codes' => $codes] = mfaCodesFor($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountDisableAction($component);
    mfaSetDisableRecoveryData($component, $codes[0]);

    $component->callMountedAction();

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    expect($fresh->app_authentication_secret)->toBeNull()
        ->and($fresh->app_authentication_recovery_codes)->toBeNull();
});

test('disabling mfa revokes every other session of the user', function () {
    // Chi disattiva ha appena dimostrato il possesso del fattore: la sua
    // sessione corrente sopravvive, tutte le altre muoiono — un cookie
    // rubato non resta attivo su un account che ha appena perso la
    // protezione forte (#159).
    ['provider' => $provider] = mfaCodesFor($this->admin);
    $code = $provider->getCurrentCode($this->admin);

    $otherUser = User::factory()->forTenant($this->tenant)->create();

    $currentSessionId = createSessionRowFor($this->admin, session()->getId());
    createSessionRowFor($this->admin, 'sess-altro-dispositivo');
    createSessionRowFor($otherUser, 'sess-altro-utente');

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountDisableAction($component);
    mfaSetDisableCode($component, $code);

    $component->callMountedAction();

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    expect($fresh->app_authentication_secret)->toBeNull()
        ->and(DB::table('sessions')->where('id', $currentSessionId)->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'sess-altro-dispositivo')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'sess-altro-utente')->exists())->toBeTrue();
});

test('code attempts are rate limited after five failures', function () {
    mfaCodesFor($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    foreach (range(1, 5) as $attempt) {
        mfaMountDisableAction($component);
        mfaSetDisableCode($component, '000000');

        $thrown = null;

        try {
            $component->callMountedAction();
        } catch (ValidationException $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(ValidationException::class);
    }

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    // Il 6° tentativo non viene pilotato: può trippare prima il rate limiter
    // dell'action (surface d'errore diverso). Il pin deterministico è lo
    // stato del limiter custom dell'action app-space, più il secret ancora
    // presente (nessuna disattivazione avvenuta) (#76).
    $rateLimitKey = 'pawdesk:auth:disable_app_authentication:rate_limit:'.Filament::getUserScopedAuthIdentifier();

    expect(RateLimiter::tooManyAttempts($rateLimitKey, 5))->toBeTrue()
        ->and($fresh->app_authentication_secret)->not->toBeNull();
});
