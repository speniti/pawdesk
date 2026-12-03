<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Services\PendingEmailService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create();
    $this->user = User::factory()->admin()->forTenant($this->tenant)->create(['email' => 'vecchio@example.com']);

    actingAs($this->user);
    bootFilamentPanel($this->tenant);
});

/**
 * Il mount e la manipolazione dei dati passano per l'istanza (risoluzione
 * in-memory delle action dentro i componenti schema, vedi nota in Pest.php),
 * così come la chiamata: il proxy __call del Testable su callMountedAction
 * non esegue il corpo dell'action. La notifica UI di Filament si asserisce
 * col metodo STATICO Notification::assertNotified, che pubblica le notifiche
 * pendenti del mailbox e le consuma dal pull.
 */
function mountedEmailChangeComponent(): Profile
{
    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mountEmailChangeAction($component);

    return $component;
}

test('the profile page renders the email change button', function () {
    // Pin del percorso di PRODUZIONE (review laravel-specialist 03/12/2026,
    // #159 m4): i test under mount in-memory la action, ma nulla fallirebbe
    // se il render del bottone si rompesse (es. regressione sul belowContent
    // del campo email). Questo pin esercita il render reale dello schema.
    Livewire::test(Profile::class)->assertSee('Cambia email');
});

test('without mfa the change proceeds with only the new address', function () {
    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => 'nuovo@example.com']);

    $component->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('nuovo@example.com');

    FilamentNotification::assertNotified('Link di conferma inviato');

    Notification::assertSentTo(
        Notification::route('mail', 'nuovo@example.com'),
        EmailChangeConfirmationNotification::class,
    );
});

test('with mfa active the code is required', function () {
    mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => 'nuovo@example.com']);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();
});

test('with mfa active the current code authorizes the request', function () {
    ['provider' => $provider] = mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, [
        'newEmail' => 'nuovo@example.com',
        'code' => $provider->getCurrentCode($this->user),
    ]);

    $component->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('nuovo@example.com');

    FilamentNotification::assertNotified('Link di conferma inviato');
});

test('with mfa active a recovery code authorizes the request', function () {
    ['codes' => $codes] = mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, [
        'newEmail' => 'nuovo@example.com',
        'useRecoveryCode' => true,
        'recoveryCode' => $codes[0],
    ]);

    $component->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('nuovo@example.com');

    FilamentNotification::assertNotified('Link di conferma inviato');
});

test('code attempts are rate limited after five failures', function () {
    mfaCodesFor($this->user);

    foreach (range(1, 5) as $attempt) {
        $component = mountedEmailChangeComponent();

        setMountedActionData($component, [
            'newEmail' => 'nuovo@example.com',
            'code' => '000000',
        ]);

        $thrown = null;

        try {
            $component->callMountedAction();
        } catch (ValidationException $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(ValidationException::class);
    }

    $rateLimitKey = 'pawdesk:auth:email_change:rate_limit:'.Filament::getUserScopedAuthIdentifier();

    expect(RateLimiter::tooManyAttempts($rateLimitKey, 5))->toBeTrue()
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();
});

test('a verified code cannot be replayed for a second request', function () {
    ['provider' => $provider] = mfaCodesFor($this->user);
    $code = $provider->getCurrentCode($this->user);

    $first = mountedEmailChangeComponent();

    setMountedActionData($first, ['newEmail' => 'primo@example.com', 'code' => $code]);

    $first->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('primo@example.com');

    $second = mountedEmailChangeComponent();

    setMountedActionData($second, ['newEmail' => 'secondo@example.com', 'code' => $code]);

    $thrown = null;

    try {
        $second->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    // Anti-replay (shouldPreventCodeReuse): lo stesso timestep non autorizza
    // una seconda richiesta — chi ha letto un codice una volta non lo
    // riutilizza per muovere l'identità un'altra volta (#159).
    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('primo@example.com');
});

test('a malformed new address is rejected before any verification', function (string $malformed) {
    // Discipline del campo email vendor riprese sul newEmail (review
    // security-engineer 03/12/2026, #159 m3): oltre 255 caratteri la colonna
    // users.email rifiuterebbe al save con un 500 sulla pagina pubblica di
    // conferma; '<>' non devono raggiungere routing e header mail.
    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => $malformed]);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.newEmail')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();
})->with([
    'over 255 characters' => [str_repeat('a', 250).'@example-overflow.com'],
    'angle brackets' => ['nuovo@example.com<>'],
]);
