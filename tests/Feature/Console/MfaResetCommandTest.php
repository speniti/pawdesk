<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\MfaResetNotification;
use App\Services\PendingEmailService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Mail::fake();
    Notification::fake();
});

test('mfa reset clears the secret and the recovery codes', function () {
    $user = User::factory()->withMfa()->create();
    $log = Log::spy();

    artisan('pawdesk:mfa-reset', ['user' => (string) $user->getKey(), '--force' => true])
        ->expectsOutputToContain('MFA azzerata')
        ->assertSuccessful();

    expect($user->fresh()->app_authentication_secret)->toBeNull()
        ->and($user->fresh()->app_authentication_recovery_codes)->toBeNull();

    // Payload audit log pinnato: id numerico, hash SHA-1 dell'email (mai la
    // PII in chiaro), reason assente = stringa vuota e operator assente =
    // null (#21, #76).
    $log->shouldHaveReceived('info')->once()->with('mfa-reset eseguito', [
        'user_id' => $user->getKey(),
        'email_sha1' => hash('sha1', $user->email),
        'reason' => '',
        'operator' => null,
    ]);

    Notification::assertSentTo($user, MfaResetNotification::class);
});

test('mfa reset audit log records the operator when provided', function () {
    // Un tool escrowato che disattiva il fattore forte dell'account deve
    // poter registrare CHI ha eseguito l'operazione, non solo il perché
    // (review laravel-specialist 30/11/2026, spec §3.6, #76).
    $user = User::factory()->withMfa()->create();
    $log = Log::spy();

    artisan('pawdesk:mfa-reset', ['user' => (string) $user->getKey(), '--force' => true, '--operator' => 'simone.peniti'])
        ->assertSuccessful();

    $log->shouldHaveReceived('info')->once()->with('mfa-reset eseguito', [
        'user_id' => $user->getKey(),
        'email_sha1' => hash('sha1', $user->email),
        'reason' => '',
        'operator' => 'simone.peniti',
    ]);
});

test('mfa reset notifies the pending email address too', function () {
    $user = User::factory()->withMfa()->create();

    app(PendingEmailService::class)->issueChange($user, 'nuova@example.com');

    artisan('pawdesk:mfa-reset', ['user' => (string) $user->getKey(), '--force' => true])
        ->assertSuccessful();

    Notification::assertSentTo($user, MfaResetNotification::class);

    // L'indirizzo pending non è un model notifiable: il comando passa da una
    // notifica on-demand via AnonymousNotifiable (route mail) (#22, #76).
    Notification::assertSentOnDemand(
        MfaResetNotification::class,
        fn (MfaResetNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'nuova@example.com',
    );
});

test('mfa reset revokes every session of the user', function () {
    // Chi chiede il reset ha perso il fattore forte dopo una verifica umana
    // fuori banda: le sessioni attive non sono più fidate, tutte muoiono —
    // nessuna eccezione, il comando non ha sessione "corrente" da salvare
    // (#159).
    $user = User::factory()->withMfa()->create();
    $other = User::factory()->create();

    createSessionRowFor($user, 'sess-1');
    createSessionRowFor($user, 'sess-2');
    createSessionRowFor($other, 'sess-altro-utente');

    artisan('pawdesk:mfa-reset', ['user' => (string) $user->getKey(), '--force' => true])
        ->assertSuccessful();

    expect(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);
});

test('mfa reset revokes the sessions before clearing the mfa secret', function () {
    // Pin dell'ordine fail-safe (review laravel-specialist 03/12/2026, m2;
    // review test-automator 03/12/2026, I6.1): le due operazioni girano
    // senza transazione e la direzione del fallimento conta — al momento del
    // save del modello (clear del fattore) le sessioni devono già essere
    // morte. Invertire revoca e clear farebbe morire questo test.
    $user = User::factory()->withMfa()->create();

    createSessionRowFor($user, 'sess-1');

    $sessionsAtSaveTime = null;

    Event::listen('eloquent.updating: '.User::class, function () use ($user, &$sessionsAtSaveTime): void {
        $sessionsAtSaveTime = DB::table('sessions')->where('user_id', $user->getKey())->count();
    });

    artisan('pawdesk:mfa-reset', ['user' => (string) $user->getKey(), '--force' => true])
        ->assertSuccessful();

    expect($sessionsAtSaveTime)->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0);
});

test('mfa reset without force asks for confirmation and aborts keeping the secret', function () {
    $user = User::factory()->withMfa()->create();

    createSessionRowFor($user, 'sess-attiva');

    artisan('pawdesk:mfa-reset', ['user' => $user->email])
        ->expectsConfirmation('Azzerare la MFA di '.$user->email.'? La verifica umana (fuori dalla mailbox) è già stata completata?', 'no')
        ->expectsOutputToContain('Operazione annullata')
        ->assertSuccessful();

    // L'annullamento non deve toccare nulla: secret intatto, nessuna notifica
    // e le sessioni restano vive (review test-automator 03/12/2026, I6.2 —
    // una revoca spostata prima del confirm verrebbe colta qui).
    expect($user->fresh()->app_authentication_secret)->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'sess-attiva')->exists())->toBeTrue();

    Notification::assertNothingSent();
});

test('mfa reset with confirmed interactive prompt performs the reset', function () {
    $user = User::factory()->withMfa()->create();

    artisan('pawdesk:mfa-reset', ['user' => $user->email])
        ->expectsConfirmation('Azzerare la MFA di '.$user->email.'? La verifica umana (fuori dalla mailbox) è già stata completata?', 'yes')
        ->assertSuccessful();

    expect($user->fresh()->app_authentication_secret)->toBeNull()
        ->and($user->fresh()->app_authentication_recovery_codes)->toBeNull();

    Notification::assertSentTo($user, MfaResetNotification::class);
});

test('mfa reset accepts an email identifier', function () {
    $user = User::factory()->withMfa()->create();

    artisan('pawdesk:mfa-reset', ['user' => $user->email, '--force' => true])
        ->assertSuccessful();

    expect($user->fresh()->app_authentication_secret)->toBeNull();
});

test('mfa reset fails for an unknown user', function () {
    artisan('pawdesk:mfa-reset', ['user' => 'no-one@example.com', '--force' => true])
        ->expectsOutputToContain('Utente non trovato')
        ->assertFailed();
});
