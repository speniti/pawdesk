<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Support\Facades\DB;

test('the user model implements the vendor mfa contracts', function () {
    $user = User::factory()->create();

    expect($user)->toBeInstanceOf(HasAppAuthentication::class)
        ->and($user)->toBeInstanceOf(HasAppAuthenticationRecovery::class);
});

test('the mfa secret is stored encrypted at rest and hidden from serialization', function () {
    $user = User::factory()->withMfa()->create();

    // whereKey() esiste solo sull'Eloquent Builder: su DB::table() verrebbe
    // parsato come dynamic where sulla colonna "key" (inesistente) e sqlite
    // lo maschererebbe come stringa letterale, restituendo sempre NULL.
    $raw = DB::table('users')->where('id', $user->getKey())->value('app_authentication_secret');

    expect($raw)->toBeString()
        ->and($raw)->not->toBe($user->app_authentication_secret)
        ->and($raw)->not->toContain($user->app_authentication_secret)
        ->and($user->toArray())->not->toHaveKey('app_authentication_secret');
});

test('recovery codes are stored as hashes and verified through the provider', function () {
    $user = User::factory()->create();
    $provider = AppAuthentication::make();

    $codes = ['aaaaaa-bbbbbb', 'cccccc-dddddd'];
    $provider->saveRecoveryCodes($user, $codes);

    $stored = $user->fresh()->app_authentication_recovery_codes;

    expect($stored)->toBeArray()->toHaveCount(2)
        ->and($stored)->not->toBe($codes)
        ->and($user->toArray())->not->toHaveKey('app_authentication_recovery_codes')
        ->and($provider->verifyRecoveryCode('aaaaaa-bbbbbb', $user))->toBeTrue()
        ->and($provider->verifyRecoveryCode('aaaaaa-bbbbbb', $user))->toBeFalse()
        ->and($provider->verifyRecoveryCode('zzzzzz-xxxxxx', $user))->toBeFalse();
});
