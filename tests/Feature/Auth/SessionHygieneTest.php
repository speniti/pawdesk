<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SessionsRevokedNotification;
use App\Support\SessionRevocation;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create();
    $this->user = User::factory()->forTenant($this->tenant)->create();

    actingAs($this->user);
    bootFilamentPanel($this->tenant);
});

/**
 * Il mount e la manipolazione dei dati passano per l'istanza (risoluzione
 * in-memory delle action nei componenti schema, vedi nota in Pest.php).
 * Le righe di sessione sono reali sulla tabella sessions tramite
 * createSessionRowFor: la revoca opera per SQL diretto.
 */
function profileComponent(): Profile
{
    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    return $component;
}

test('disconnecting other devices with mfa requires the step-up code', function () {
    mfaCodesFor($this->user);

    createSessionRowFor($this->user, 'sess-altro-1');

    $component = profileComponent();

    $component->mountAction('disconnectOtherDevices', [], ['schemaComponent' => 'content']);

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and(DB::table('sessions')->where('user_id', $this->user->getKey())->count())->toBe(1);

    Notification::assertNothingSent();
});

test('disconnecting other devices with mfa succeeds with a valid code and keeps the current session', function () {
    ['provider' => $provider] = mfaCodesFor($this->user);

    $currentId = session()->getId();

    createSessionRowFor($this->user, $currentId);
    createSessionRowFor($this->user, 'sess-altro-1');
    createSessionRowFor($this->user, 'sess-altro-2');

    $other = User::factory()->create();
    createSessionRowFor($other, 'sess-di-altro-utente');

    $component = profileComponent();

    $component->mountAction('disconnectOtherDevices', [], ['schemaComponent' => 'content']);
    setMountedActionData($component, ['code' => $provider->getCurrentCode($this->user)]);
    $component->callMountedAction();

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->pluck('id')->all())
        ->toBe([$currentId])
        ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class);
});

test('disconnecting other devices with mfa succeeds with a recovery code', function () {
    ['codes' => $codes] = mfaCodesFor($this->user);

    $currentId = session()->getId();

    createSessionRowFor($this->user, $currentId);
    createSessionRowFor($this->user, 'sess-altro-1');

    $component = profileComponent();

    $component->mountAction('disconnectOtherDevices', [], ['schemaComponent' => 'content']);
    setMountedActionData($component, ['useRecoveryCode' => true, 'recoveryCode' => $codes[0]]);
    $component->callMountedAction();

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->pluck('id')->all())
        ->toBe([$currentId]);

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class);
});

test('without mfa the disconnect proceeds with the confirmation only', function () {
    createSessionRowFor($this->user, 'sess-altro-1');
    createSessionRowFor($this->user, 'sess-altro-2');

    $component = profileComponent();

    $component->mountAction('disconnectOtherDevices', [], ['schemaComponent' => 'content']);
    $component->callMountedAction();

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->count())->toBe(0);

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class);
});

test('revoking a single session with mfa requires the step-up code', function () {
    mfaCodesFor($this->user);

    createSessionRowFor($this->user, 'sess-altro-1');

    $component = profileComponent();

    mountRevokeSessionAction($component, 'sess-altro-1');

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and(DB::table('sessions')->where('id', 'sess-altro-1')->exists())->toBeTrue();
});

test('revoking a single session with mfa succeeds with a valid code', function () {
    ['provider' => $provider] = mfaCodesFor($this->user);

    createSessionRowFor($this->user, 'sess-altro-1');
    createSessionRowFor($this->user, 'sess-altro-2');

    $component = profileComponent();

    mountRevokeSessionAction($component, 'sess-altro-1');
    setMountedActionData($component, ['code' => $provider->getCurrentCode($this->user)]);
    $component->callMountedAction();

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->pluck('id')->all())
        ->toBe(['sess-altro-2']);

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class);
});

test('without mfa a single revoke proceeds with the confirmation only', function () {
    createSessionRowFor($this->user, 'sess-altro-1');

    $component = profileComponent();

    mountRevokeSessionAction($component, 'sess-altro-1');
    $component->callMountedAction();

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->count())->toBe(0);

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class);
});

test('a forged session id belonging to another user deletes nothing', function () {
    $other = User::factory()->create();

    createSessionRowFor($other, 'sess-altrui');

    $component = profileComponent();

    mountRevokeSessionAction($component, 'sess-altrui');
    $component->callMountedAction();

    expect(DB::table('sessions')->where('id', 'sess-altrui')->exists())->toBeTrue();

    Notification::assertNothingSent();
});

test('the current session can never be revoked by the single revoke', function () {
    // La UI non offre la revoca sulla riga corrente; lato server il rifiuto
    // è esplicito: un wire:call contraffatto con l'id della sessione
    // corrente non deve potersi disconnettere da solo passando per la
    // semantiche della revoca singola (il logout esiste già altrove).
    $currentId = session()->getId();

    createSessionRowFor($this->user, $currentId);
    createSessionRowFor($this->user, 'sess-altro-1');

    $component = profileComponent();

    mountRevokeSessionAction($component, $currentId);
    $component->callMountedAction();

    expect(DB::table('sessions')->where('id', $currentId)->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'sess-altro-1')->exists())->toBeTrue();

    Notification::assertNothingSent();
});

test('the sessions list shows only own sessions', function () {
    $other = User::factory()->create();

    $currentId = session()->getId();

    createSessionRowFor($this->user, $currentId);
    createSessionRowFor($other, 'sess-altrui');

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    $schema = $component->getSchema('content');

    $currentRow = $schema->getComponent('session-'.SessionRevocation::surrogateFor($currentId));
    $foreignRow = $schema->getComponent('session-'.SessionRevocation::surrogateFor('sess-altrui'));

    expect($currentRow)->not->toBeNull()
        ->and($foreignRow)->toBeNull();
});

test('the current device row has no revoke action while the other rows do', function () {
    $currentId = session()->getId();

    createSessionRowFor($this->user, $currentId);
    createSessionRowFor($this->user, 'sess-mia-2');

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    $schema = $component->getSchema('content');

    $currentRow = $schema->getComponent('session-'.SessionRevocation::surrogateFor($currentId));

    assert($currentRow instanceof TextEntry);

    $otherRow = $schema->getComponent('session-'.SessionRevocation::surrogateFor('sess-mia-2'));

    assert($otherRow instanceof TextEntry);

    $suffixActions = array_values($otherRow->getSuffixActions());

    expect($suffixActions)->toHaveCount(1);

    $revokeAction = $suffixActions[0];

    // Il surrogato (sha256 non reversibile) sostituisce l'id nel markup: con
    // driver database l'id È il valore del cookie di sessione — scriverlo in
    // wire:key o negli argomenti action permetterebbe a JS same-origin di
    // leggere gli id delle sessioni sorelle bypassando HttpOnly (review
    // security #161 s2).
    expect($currentRow->getSuffixActions())->toBeEmpty()
        ->and($revokeAction->getArguments())->toBe(['session' => SessionRevocation::surrogateFor('sess-mia-2')])
        ->and(json_encode($revokeAction->getArguments()))->not->toContain('sess-mia-2');
});

test('the kill-switch with no other sessions still signals detection with the zero-case wording', function () {
    // Con solo la sessione corrente il kill-switch non disconnette nulla, MA
    // la mail parte comunque: è il segnale di detection se l'uso non era
    // dell'utente (review laravel-specialist #161 m1). Il testo però non
    // deve dire "0 sessioni sono state disconnesse".
    $notification = new SessionsRevokedNotification(0, 'MozillaTest/1.0');

    $mail = $notification->toMail($this->user);

    $texts = implode("\n", $mail->introLines);

    expect($texts)->toContain("Nessun'altra sessione era attiva")
        ->not->toContain('0 sessioni sono state disconnesse');
});

test('the zero-session kill-switch on the page sends the detection notice', function () {
    // Solo la sessione corrente: nessuna riga da disconnettere, notifica comunque.
    $component = profileComponent();

    $component->mountAction('disconnectOtherDevices', [], ['schemaComponent' => 'content']);
    $component->callMountedAction();

    Notification::assertSentTo($this->user, SessionsRevokedNotification::class, function (SessionsRevokedNotification $notification): bool {
        return $notification->count === 0;
    });
});
