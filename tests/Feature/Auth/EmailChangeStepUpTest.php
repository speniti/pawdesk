<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Services\PendingEmailService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Schema;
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

test('a forged profile save cannot change the email address directly', function () {
    // La difesa principale del flusso (#159, review test-automator I1): il
    // campo email è disabled + dehydrated(false) e handleRecordUpdate fa
    // unset($data['email']) — una request Livewire contraffatta che
    // reintroduce data.email NON deve poter scrivere l'identità bypassando
    // step-up e conferma. Pilotato con MFA attiva: il caso a maggior rischio.
    mfaCodesFor($this->user);

    Livewire::test(Profile::class)
        ->assertFormFieldIsDisabled('email')
        ->set('data.email', 'attaccante@example.com')
        ->call('save');

    expect($this->user->refresh()->email)->toBe('vecchio@example.com')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();
});

test('the profile page renders the email change button', function () {
    // Pin del percorso di PRODUZIONE (review laravel-specialist 03/12/2026,
    // #159 m4): i test under mount in-memory la action, ma nulla fallirebbe
    // se il render del bottone si rompesse (es. regressione sull'affix
    // action del campo email). Questo pin esercita il render reale dello
    // schema.
    Livewire::test(Profile::class)->assertSee('Cambia email');
});

test('the email change action is a suffix action of the email field', function () {
    // #178: la CTA vive DENTRO il campo (suffixAction del vendor — cliccabile
    // su campo disabled, HasAffixes), non come blocco belowContent che la
    // staccava visivamente dal campo. Un revert a belowContent svuota le
    // affix actions e fa morire questo test.
    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    $schema = $component->getSchema('form');

    assert($schema instanceof Schema);

    $emailField = $schema->getComponent('email');

    assert($emailField instanceof TextInput);

    $suffixNames = collect($emailField->getSuffixActions())
        ->map(fn (Action $action): string => $action->getName())
        ->all();

    expect($suffixNames)->toContain('changeEmail');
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

test('with mfa active a recovery code authorizes the request and is burned by the success', function () {
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, [
        'newEmail' => 'nuovo@example.com',
        'useRecoveryCode' => true,
        'recoveryCode' => $codes[0],
    ]);

    $component->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('nuovo@example.com')
        // Single-use (review test-automator 03/12/2026, I4): il codice
        // consumato dal successo non autorizza più nulla.
        ->and($provider->verifyRecoveryCode($codes[0], $this->user->fresh()))->toBeFalse();

    FilamentNotification::assertNotified('Link di conferma inviato');
});

test('with mfa active invalid proofs are rejected with their validation messages', function (array $proofData, string $errorKey, string $message) {
    mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, [...$proofData, 'newEmail' => 'nuovo@example.com']);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors()[$errorKey] ?? [])->toContain($message)
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();
})->with([
    'invalid totp' => [
        ['code' => '000000'],
        'mountedActions.0.data.code',
        'Il codice non è valido. Riprova.',
    ],
    'invalid recovery code' => [
        ['useRecoveryCode' => true, 'recoveryCode' => 'NON-VALIDO-123'],
        'mountedActions.0.data.recoveryCode',
        'Codice di recupero non valido.',
    ],
]);

test('the recovery path ignores a stale totp value left in the state', function () {
    // Pin della parity vendor dehydrated + validatedWhenNotDehydrated(false)
    // sul campo code (review laravel-specialist 03/12/2026 m1, fix dd0fb71):
    // nel percorso recovery il valore TOTP residuo nello stato (es. refuso
    // prima di cliccare "Usa un codice di recupero") NON è validato — senza
    // quella coppia, il campo verrebbe validato e il recupero fallirebbe con
    // "Il codice non è valido" (review test-automator 03/12/2026, I4.4).
    ['codes' => $codes] = mfaCodesFor($this->user);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, [
        'newEmail' => 'nuovo@example.com',
        'code' => '000000',
        'useRecoveryCode' => true,
        'recoveryCode' => $codes[0],
    ]);

    $component->callMountedAction();

    expect(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBe('nuovo@example.com');
});

test('step-up with an already taken email rejects the request and consumes the factor', function () {
    // Contratto documentato (review test-automator 03/12/2026, I4.1): Laravel
    // valida tutti i campi in una sola passata, quindi l'email occupata
    // rifiuta la richiesta ma il fattore usato è già consumato. È la scelta
    // fail-closed anti-oracolo — nessun "riprova con lo stesso codice", il
    // limiter resta la seconda linea di difesa.
    ['provider' => $provider] = mfaCodesFor($this->user);
    $code = $provider->getCurrentCode($this->user);

    User::factory()->create(['email' => 'occupata@example.com']);

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => 'occupata@example.com', 'code' => $code]);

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

    // Lo stesso timestep non autorizza una seconda richiesta.
    $second = mountedEmailChangeComponent();

    setMountedActionData($second, ['newEmail' => 'altra@example.com', 'code' => $code]);

    $secondThrown = null;

    try {
        $second->callMountedAction();
    } catch (ValidationException $exception) {
        $secondThrown = $exception;
    }

    expect($secondThrown)->toBeInstanceOf(ValidationException::class)
        ->and($secondThrown?->errors())->toHaveKey('mountedActions.0.data.code');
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

test('a tripped user limiter blocks even valid proofs without burning the recovery code', function (string $proof) {
    // Il guard beforeFormValidated deve bloccare PRIMA della verifica: un
    // brute force da IP ruotati (che aggira il limiter Filament per-IP) con
    // un codice valido non passa, e il blocco non consuma il codice di
    // recupero inviato (review test-automator 03/12/2026, I2).
    ['provider' => $provider, 'codes' => $codes] = mfaCodesFor($this->user);

    $rateLimitKey = 'pawdesk:auth:email_change:rate_limit:'.Filament::getUserScopedAuthIdentifier();

    foreach (range(1, 5) as $attempt) {
        RateLimiter::hit($rateLimitKey);
    }

    $data = ['newEmail' => 'nuovo@example.com'];

    if ($proof === 'totp') {
        $data['code'] = $provider->getCurrentCode($this->user);
    } else {
        $data['useRecoveryCode'] = true;
        $data['recoveryCode'] = $codes[0];
    }

    $component = mountedEmailChangeComponent();

    setMountedActionData($component, $data);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])
        ->toContain('Troppi tentativi. Riprova più tardi.')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();

    if ($proof === 'recovery') {
        expect($provider->verifyRecoveryCode($codes[0], $this->user->fresh()))->toBeTrue();
    }
})->with([
    'valid totp blocked by tripped limiter' => ['totp'],
    'valid recovery code blocked by tripped limiter' => ['recovery'],
]);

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

test('an rfc-valid quoted local-part address is rejected only by the bracket rule', function (string $malformed) {
    // Discipline del campo email vendor riprese sul newEmail (review
    // security-engineer 03/12/2026, #159 m3; review test-automator 03/12/2026,
    // C1): i local-part quotati RFC 5322 PASSANO la regola ->email() — la
    // verifica empirica è nell'asserzione a messaggio ESATTO: l'unico errore
    // possibile proviene da notRegex sui '<>' (che non devono raggiungere
    // routing e header mail). Se la regola venisse rimossa, l'input passerebbe
    // TUTTA la validazione e l'azione creerebbe il pending: il test fallisce.
    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => $malformed]);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors()['mountedActions.0.data.newEmail'] ?? [])
        ->toBe(['Il formato di nuovo indirizzo email non è valido.'])
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();
})->with([
    'rfc-quoted local part with angle-bracket open' => ['"a<b"@example.com'],
    'rfc-quoted local part with angle-bracket close' => ['"a>b"@example.com'],
]);

test('an over-long address carries the length rule error before any verification', function () {
    // maxLength(255) come difesa in profondità (#159 m3): col validator
    // egulias attuale un indirizzo >255 RFC-valido è incostruibile — il
    // parser accumula i punti nel label (LabelTooLong al secondo label >63) e
    // il local part ha tetto 64 — quindi qui email() rifiuta comunque. Il
    // pin protegge il giorno in cui la regola upstream si allentasse: senza
    // maxLength, la colonna users.email string(255) troncherebbe al save e
    // la conferma pubblica prenderebbe un 500.
    $component = mountedEmailChangeComponent();

    setMountedActionData($component, ['newEmail' => str_repeat('a', 250).'@example-overflow.com']);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors()['mountedActions.0.data.newEmail'] ?? [])
        ->toContain('Nuovo indirizzo email non può contenere più di 255 caratteri.')
        ->and(app(PendingEmailService::class)->pendingEmailFor($this->user))->toBeNull();

    Notification::assertNothingSent();
});
