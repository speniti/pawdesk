<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\MfaResetNotification;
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

    $log->shouldHaveReceived('info')->once();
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
