<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\MagicLinkService;
use Illuminate\Support\Facades\Cache;

test('resolve returns the user without consuming the token', function () {
    $user = User::factory()->create();
    $service = app(MagicLinkService::class);
    $token = (string) str($service->issueLink($user))->after('/auth/magic-link/');

    expect($service->resolve($token))->is($user)->toBeTrue() // @phpstan-ignore method.notFound (higher-order is() delega a Model::is() a runtime; stub gap del pest-plugin-phpstan, #76)
        ->and($service->isValid($token))->toBeTrue()
        ->and($service->resolve($token))->is($user)->toBeTrue() // @phpstan-ignore method.notFound (higher-order is() delega a Model::is() a runtime; stub gap del pest-plugin-phpstan, #76)
        ->and($service->isValid($token))->toBeTrue();
});

test('resolve returns null for an unknown token', function () {
    expect(app(MagicLinkService::class)->resolve(str()->random(64)))->toBeNull();
});

test('consume stays single-use after the lock introduction', function () {
    $user = User::factory()->create();
    $service = app(MagicLinkService::class);
    $token = (string) str($service->issueLink($user))->after('/auth/magic-link/');

    expect($service->consume($token))->is($user)->toBeTrue() // @phpstan-ignore method.notFound (higher-order is() delega a Model::is() a runtime; stub gap del pest-plugin-phpstan, #76)
        ->and($service->consume($token))->toBeNull()
        ->and($service->resolve($token))->toBeNull();
});

test('consume returns null without pulling the token when the lock is held', function () {
    $user = User::factory()->create();
    $service = app(MagicLinkService::class);
    $token = (string) str($service->issueLink($user))->after('/auth/magic-link/');

    // Race deterministica: il lock di consume è acquisito MANUALMENTE prima
    // del tentativo, senza rilascio — il concorrente simulato non può più
    // estrarre il token entro il timeout di block() (#24, #76).
    $lock = Cache::lock('magic-link:consume:'.hash('sha256', $token), 5);

    expect($lock->get())->toBeTrue();

    expect($service->consume($token))->toBeNull()
        // LockTimeoutException = "link non disponibile", NON consumato: il
        // token resta valido e il legittimo proprietario può riprovare.
        ->and($service->isValid($token))->toBeTrue();

    $lock->release();
});
