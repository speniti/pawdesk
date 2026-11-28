<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => ['role' => UserRole::Admin]);
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'role' => UserRole::Staff,
        ];
    }

    // Membrazione al momento della creazione (#83): sostituisce il pattern
    // ripetuto "create() + ->tenants()->attach($tenant)" diffuso nei test.
    public function forTenant(Tenant $tenant): static
    {
        return $this->afterCreating(fn (User $user) => $user->tenants()->attach($tenant));
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => ['email_verified_at' => null]);
    }

    // Iscrizione MFA completa di secret e recovery codes: i codici in chiaro
    // NON sono recuperabili dopo la creazione (il provider li hash-a) — i test
    // che servono del plaintext generano i codici manualmente come in
    // MfaStorageTest, non con questo stato.
    public function withMfa(): static
    {
        return $this->afterCreating(function (User $user): void {
            $provider = AppAuthentication::make();

            $provider->saveSecret($user, $provider->generateSecret());
            $provider->saveRecoveryCodes($user, $provider->generateRecoveryCodes());
        });
    }
}
