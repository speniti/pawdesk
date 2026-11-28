<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\MagicLinkService;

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
