<?php

declare(strict_types=1);

use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdminDemotedNotification;
use App\Notifications\AdminGrantedNotification;
use App\Notifications\MagicLinkNotification;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Il key del limiter è scoped all'utente operante: si risolve SOLO dopo
    // l'autenticazione (sopra), mai alla costruzione del contesto.
    $this->rateLimitKey = 'pawdesk:auth:admin_grant:rate_limit:'.Filament::getUserScopedAuthIdentifier();
});

test('creating an admin user with mfa requires a step-up code', function () {
    mfaCodesFor($this->admin);

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'admin',
        ])
        ->assertHasFormErrors(['code']);

    expect(User::where('email', $newUserData->email)->exists())->toBeFalse();

    Notification::assertNothingSent();
});

test('creating an admin user with mfa succeeds with a valid code', function () {
    ['provider' => $provider] = mfaCodesFor($this->admin);

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'admin',
            'code' => $provider->getCurrentCode($this->admin),
        ])
        ->assertHasNoFormErrors();

    $createdUser = User::where('email', $newUserData->email)->first();

    expect($createdUser)->not->toBeNull()
        ->and($createdUser->role->value)->toBe('admin');

    Notification::assertSentTo($createdUser, MagicLinkNotification::class);
});

test('creating an admin user with mfa succeeds with a recovery code', function () {
    ['codes' => $codes] = mfaCodesFor($this->admin);

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'admin',
            'useRecoveryCode' => true,
            'recoveryCode' => $codes[0],
        ])
        ->assertHasNoFormErrors();

    expect(User::where('email', $newUserData->email)->exists())->toBeTrue();
});

test('creating a staff user with mfa requires no step-up code', function () {
    mfaCodesFor($this->admin);

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'staff',
        ])
        ->assertHasNoFormErrors();

    expect(User::where('email', $newUserData->email)->exists())->toBeTrue();

    // Il magic link di invito arriva comunque; ciò che NON deve partire è
    // la notifica di concessione Admin (ruolo Staff).
    Notification::assertNotSentTo(User::where('email', $newUserData->email)->first(), AdminGrantedNotification::class);
});

test('creating an admin user without operating mfa requires no code and still notifies the other admins', function () {
    $otherAdmin = User::factory()->admin()->forTenant($this->tenant)->create();

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'admin',
        ])
        ->assertHasNoFormErrors();

    $createdUser = User::where('email', $newUserData->email)->first();

    expect($createdUser)->not->toBeNull();

    Notification::assertSentTo($otherAdmin, AdminGrantedNotification::class);
});

test('creating an admin user notifies the other tenant admins except the actor', function () {
    ['provider' => $provider] = mfaCodesFor($this->admin);

    $otherAdmin = User::factory()->admin()->forTenant($this->tenant)->create();
    $staffUser = User::factory()->forTenant($this->tenant)->create();
    $otherTenantAdmin = User::factory()->admin()->create();

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'admin',
            'code' => $provider->getCurrentCode($this->admin),
        ])
        ->assertHasNoFormErrors();

    $createdUser = User::where('email', $newUserData->email)->first();

    Notification::assertSentTo($otherAdmin, AdminGrantedNotification::class);
    Notification::assertSentTo($createdUser, AdminGrantedNotification::class);
    Notification::assertNotSentTo($this->admin, AdminGrantedNotification::class);
    Notification::assertNotSentTo($staffUser, AdminGrantedNotification::class);
    Notification::assertNotSentTo($otherTenantAdmin, AdminGrantedNotification::class);
});

test('promoting a staff user to admin with mfa requires a step-up code', function () {
    mfaCodesFor($this->admin);

    $targetUser = User::factory()->forTenant($this->tenant)->create();

    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => $targetUser->name,
            'role' => 'admin',
        ])
        ->assertHasTableActionErrors(['code']);

    expect($targetUser->refresh()->role->value)->toBe('staff');
});

test('promoting a staff user to admin with mfa succeeds with a valid code and notifies the other admins', function () {
    ['provider' => $provider] = mfaCodesFor($this->admin);

    $otherAdmin = User::factory()->admin()->forTenant($this->tenant)->create();
    $targetUser = User::factory()->forTenant($this->tenant)->create();

    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => $targetUser->name,
            'role' => 'admin',
            'code' => $provider->getCurrentCode($this->admin),
        ])
        ->assertHasNoTableActionErrors();

    expect($targetUser->refresh()->role->value)->toBe('admin');

    Notification::assertSentTo($otherAdmin, AdminGrantedNotification::class);
    Notification::assertSentTo($targetUser, AdminGrantedNotification::class);
    Notification::assertNotSentTo($this->admin, AdminGrantedNotification::class);
});

test('editing an existing admin without a role change requires no step-up code', function () {
    mfaCodesFor($this->admin);

    $targetUser = User::factory()->admin()->forTenant($this->tenant)->create();

    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => 'Nome Aggiornato',
            'role' => 'admin',
        ])
        ->assertHasNoTableActionErrors();

    expect($targetUser->refresh()->name)->toBe('Nome Aggiornato');

    Notification::assertNotSentTo($targetUser, AdminGrantedNotification::class);
});

test('demoting an admin to staff requires no step-up code and notifies the other admins', function () {
    // La demozione NON è un'escalation: nessun secondo fattore richiesto.
    // Ma non è nemmeno silenziosa (review security 04/12/2026, #160 s1):
    // senza notifica un attaccante con la sessione rubata può prima
    // demuovere tutti gli altri Admin acceccando la detection e poi
    // creare il proprio Admin senza che nessuno venga avvisato.
    ['provider' => $provider] = mfaCodesFor($this->admin);

    $otherAdmin = User::factory()->admin()->forTenant($this->tenant)->create();
    $targetUser = User::factory()->admin()->forTenant($this->tenant)->create();

    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => $targetUser->name,
            'role' => 'staff',
        ])
        ->assertHasNoTableActionErrors();

    expect($targetUser->refresh()->role->value)->toBe('staff');

    Notification::assertNotSentTo($targetUser, AdminGrantedNotification::class);
    Notification::assertNotSentTo($otherAdmin, AdminGrantedNotification::class);
    Notification::assertNotSentTo($this->admin, AdminGrantedNotification::class);

    Notification::assertSentTo($otherAdmin, AdminDemotedNotification::class);
    Notification::assertNotSentTo($this->admin, AdminDemotedNotification::class);
    Notification::assertNotSentTo($targetUser, AdminDemotedNotification::class);
});

test('failed step-up attempts on admin creation are rate limited after five failures', function () {
    mfaCodesFor($this->admin);

    $rateLimitKey = $this->rateLimitKey;

    $newUserData = User::factory()->make();

    foreach (range(1, 5) as $attempt) {
        Livewire::test(ManageUsers::class)
            ->callAction('create', data: [
                'name' => $newUserData->name,
                'email' => $newUserData->email,
                'role' => 'admin',
                'code' => '000000',
            ])
            ->assertHasFormErrors(['code']);
    }

    expect(RateLimiter::tooManyAttempts($rateLimitKey, 5))->toBeTrue();
});

test('staff submissions do not consume the step-up rate limiter', function () {
    mfaCodesFor($this->admin);

    $rateLimitKey = $this->rateLimitKey;

    foreach (range(1, 3) as $attempt) {
        $newUserData = User::factory()->make();

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: [
                'name' => $newUserData->name,
                'email' => $newUserData->email,
                'role' => 'staff',
            ])
            ->assertHasNoFormErrors();
    }

    expect(RateLimiter::attempts($rateLimitKey))->toBe(0);
});

test('staff submissions do not trip the vendor action rate limit cap', function () {
    // Il canale vendor ->rateLimit() (rateLimitCap) deve restare CHIUSO per i
    // ruoli Staff (ramo null del ternario su isHidden): l'onboarding in serie
    // di Staff da parte di un attore con MFA attiva non è un'escalation e non
    // deve esaurire il tetto per submit — l'inversione del ternario bloccherebbe
    // la sesta creazione con un falso positivo di rate limit (review 3 #160,
    // mutazione sopravvissuta senza questo pin).
    mfaCodesFor($this->admin);

    foreach (range(1, 6) as $attempt) {
        $newUserData = User::factory()->make();

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: [
                'name' => $newUserData->name,
                'email' => $newUserData->email,
                'role' => 'staff',
            ])
            ->assertHasNoFormErrors();

        expect(User::where('email', $newUserData->email)->exists())->toBeTrue();
    }
});
