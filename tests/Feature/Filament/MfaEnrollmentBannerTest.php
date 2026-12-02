<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
});

test('an admin without mfa sees the enrollment banner', function () {
    $admin = User::factory()->admin()->forTenant($this->tenant)->create();

    actingAs($admin);
    bootFilamentPanel($this->tenant);

    Livewire::test(Dashboard::class)
        ->assertSuccessful()
        ->assertSee('Attiva l\'autenticazione a due fattori')
        ->assertSee('vai al profilo');
});

test('an admin with mfa does not see the banner', function () {
    $admin = User::factory()->admin()->forTenant($this->tenant)->withMfa()->create();

    actingAs($admin);
    bootFilamentPanel($this->tenant);

    Livewire::test(Dashboard::class)
        ->assertSuccessful()
        ->assertDontSee("Attiva l'autenticazione a due fattori");
});

test('staff never sees the banner', function () {
    $staff = User::factory()->forTenant($this->tenant)->create();

    actingAs($staff);
    bootFilamentPanel($this->tenant);

    Livewire::test(Dashboard::class)
        ->assertSuccessful()
        ->assertDontSee("Attiva l'autenticazione a due fattori");
});
