<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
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

/**
 * Il Disable usa il secret GIÀ SALVATO dell'utente (nessun secret volatile
 * montato negli argomenti come nella action di attivazione): la matematica
 * TOTP resta quella reale di Google2FA, nessuno stub serve (#76).
 *
 * @return array{provider: PawDeskAppAuthentication, codes: array<string>}
 */
function mfaCodesFor(User $user): array
{
    $provider = PawDeskAppAuthentication::make();

    $provider->saveSecret($user, $provider->generateSecret());

    $codes = $provider->generateRecoveryCodes();
    $provider->saveRecoveryCodes($user, $codes);

    return ['provider' => $provider, 'codes' => $codes];
}

/**
 * Le action MFA vivono nel componente schema della pagina di profilo
 * (EditProfile::content → sezione multi-factor). Il mount via request
 * Livewire (Testable::callAction) non risolve silenziosamente le action
 * dentro i componenti schema delle pagine in Filament 5.12, mentre la
 * risoluzione in-memory sul componente renderizzato funziona: i test
 * pilotano il ciclo di vita dell'action direttamente sull'istanza
 * Livewire (stesso idioma validato in MfaSetUpActionTest, #76).
 */
function mfaMountDisableAction(Profile $component): void
{
    $component->mountAction('disableAppAuthentication', [], ['schemaComponent' => 'content']);
}

function mfaSetDisableCode(Profile $component, string $code): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['code'] = $code;
    $component->mountedActions = $mountedActions;
}

function mfaSetDisableRecoveryData(Profile $component, string $recoveryCode): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['useRecoveryCode'] = true;
    $mountedActions[0]['data']['recoveryCode'] = $recoveryCode;
    $component->mountedActions = $mountedActions;
}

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
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])->toContain('Il codice non è valido.');

    expect($this->admin->fresh()->app_authentication_secret)->not->toBeNull();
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
