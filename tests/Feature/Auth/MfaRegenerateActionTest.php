<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/MfaDisableActionTest.php';

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);
});

/**
 * Le action MFA vivono nel componente schema della pagina di profilo
 * (EditProfile::content → sezione multi-factor). Il mount via request
 * Livewire (Testable::callAction) non risolve silenziosamente le action
 * dentro i componenti schema delle pagine in Filament 5.12, mentre la
 * risoluzione in-memory sul componente renderizzato funziona: i test
 * pilotano il ciclo di vita dell'action direttamente sull'istanza
 * Livewire (stesso idioma validato in MfaDisableActionTest, #76).
 */
function mfaMountRegenerateAction(Profile $component): void
{
    $component->mountAction('regenerateAppAuthenticationRecoveryCodes', [], ['schemaComponent' => 'content']);
}

function mfaSetRegenerateCode(Profile $component, string $code): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['code'] = $code;
    $component->mountedActions = $mountedActions;
}

function mfaSetRegenerateRecoveryData(Profile $component, string $recoveryCode): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['useRecoveryCode'] = true;
    $mountedActions[0]['data']['recoveryCode'] = $recoveryCode;
    $component->mountedActions = $mountedActions;
}

test('recovery codes can be regenerated with the current code', function () {
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->admin);
    $code = $provider->getCurrentCode($this->admin);

    $beforeUser = $this->admin->fresh();

    assert($beforeUser instanceof User);

    // Catturato PRIMA della rigenerazione: i nuovi hash non devono coincidere.
    $before = $beforeUser->app_authentication_recovery_codes;

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountRegenerateAction($component);
    mfaSetRegenerateCode($component, $code);

    $component->callMountedAction();

    $storedUser = $this->admin->fresh();

    assert($storedUser instanceof User);

    $stored = $storedUser->app_authentication_recovery_codes;

    expect($stored)->toBeArray()->toHaveCount(8)
        // I nuovi hash non devono coincidere con i vecchi: rigenerazione reale.
        ->and($stored)->not->toBe($before)
        ->and($provider->verifyRecoveryCode($codes[0], $this->admin))->toBeFalse();
});

test('regeneration is rejected with an invalid code', function () {
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountRegenerateAction($component);
    mfaSetRegenerateCode($component, '000000');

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
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])->toContain('Il codice non è valido.');

    expect($provider->verifyRecoveryCode($codes[0], $this->admin))->toBeTrue();
});

test('recovery codes can be used to regenerate', function () {
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountRegenerateAction($component);
    mfaSetRegenerateRecoveryData($component, $codes[1]);

    $component->callMountedAction();

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    expect($provider->verifyRecoveryCode($codes[1], $this->admin))->toBeFalse()
        ->and($fresh->app_authentication_secret)->not->toBeNull()
        ->and($fresh->app_authentication_recovery_codes)->toBeArray()->toHaveCount(8);
});

test('regeneration attempts are rate limited after five failures', function () {
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->admin);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    foreach (range(1, 5) as $attempt) {
        mfaMountRegenerateAction($component);
        mfaSetRegenerateCode($component, '000000');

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
    // stato del limiter custom dell'action app-space, più secret e codici di
    // recupero originali intatti (nessuna rigenerazione avvenuta) (#76).
    $rateLimitKey = 'pawdesk:auth:regenerate_recovery_codes:rate_limit:'.Filament::getUserScopedAuthIdentifier();

    expect(RateLimiter::tooManyAttempts($rateLimitKey, 5))->toBeTrue()
        ->and($fresh->app_authentication_secret)->not->toBeNull()
        ->and($provider->verifyRecoveryCode($codes[0], $this->admin))->toBeTrue();
});
