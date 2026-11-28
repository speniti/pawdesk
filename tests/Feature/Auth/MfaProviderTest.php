<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

test('the panel uses the pawdesk app authentication provider', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;

    assert($provider instanceof PawDeskAppAuthentication);

    expect($provider)->toBeInstanceOf(PawDeskAppAuthentication::class) // @phpstan-ignore pest.expectation.redundant (guard runtime voluto: assert() copre solo il narrowing statico, #76)
        ->and($provider->isRecoverable())->toBeTrue()
        ->and($provider->getBrandName())->toBe('PawDesk');
});

test('the profile page renders with the mfa management section', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    Livewire::test(Profile::class)->assertSuccessful();
});
