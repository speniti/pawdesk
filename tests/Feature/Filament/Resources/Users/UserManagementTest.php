<?php

declare(strict_types=1);

use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\MagicLinkNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('creating a user from the manage modal sends them a magic link invite', function () {
    Notification::fake();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $newUserData = User::factory()->make();

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => $newUserData->name,
            'email' => $newUserData->email,
            'role' => 'staff',
        ])
        ->assertNotified();

    $createdUser = User::where('email', $newUserData->email)->first();

    expect($createdUser)->not->toBeNull()
        ->and($createdUser->email)->toBe($newUserData->email)
        ->and($createdUser->tenants->pluck('id'))->toContain($this->tenant->id);

    Notification::assertSentTo($createdUser, MagicLinkNotification::class);
});

test('editing a user from the table modal updates the record', function () {
    $targetUser = User::factory()->forTenant($this->tenant)->create();
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => 'Nome Aggiornato',
            'email' => $targetUser->email,
            'role' => 'admin',
        ])
        ->assertNotified();

    expect($targetUser->refresh())
        ->name->toBe('Nome Aggiornato')
        ->role->value->toBe('admin');
});

test('editing a user cannot change the email', function () {
    Notification::fake();

    $targetUser = User::factory()->forTenant($this->tenant)->create(['email' => 'originale@example.com']);
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Attack shape: even a crafted edit payload carrying a different email
    // must never reach the record — the field is not dehydrated on edit.
    // (L'edit promuove a admin: dal #160 la notifica AdminGrantedNotification
    // è inviata di design agli altri Admin; ciò che resta vietato è che
    // l'identità si muova — nessun magic link verso la casella contraffatta.)
    Livewire::test(ManageUsers::class)
        ->callTableAction('edit', $targetUser, data: [
            'name' => 'Nome Aggiornato',
            'email' => 'attaccante@example.com',
            'role' => 'admin',
        ])
        ->assertNotified();

    expect($targetUser->refresh())
        ->email->toBe('originale@example.com')
        ->name->toBe('Nome Aggiornato');

    Notification::assertNotSentTo($targetUser, MagicLinkNotification::class);
});

test('send access link table action sends a magic link email', function () {
    Notification::fake();

    $targetUser = User::factory()->forTenant($this->tenant)->create();
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ManageUsers::class)
        ->callTableAction('sendAccessLink', $targetUser)
        ->assertNotified();

    Notification::assertSentTo($targetUser, MagicLinkNotification::class);
});

test('email must be unique', function () {
    User::factory()->create([
        'email' => 'duplicate@example.com',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ManageUsers::class)
        ->callAction('create', data: [
            'name' => 'New User',
            'email' => 'duplicate@example.com',
            'role' => 'staff',
        ])
        ->assertHasFormErrors(['email' => 'unique']);
});

test('the authenticated user is not listed in the table', function () {
    $otherUser = User::factory()->forTenant($this->tenant)->create();
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ManageUsers::class)
        ->assertCanSeeTableRecords([$otherUser])
        ->assertCanNotSeeTableRecords([$this->admin]);
});

test('the edit modal warns that the role applies account-wide for shared users', function () {
    $secondTenant = Tenant::factory()->create();

    $sharedUser = User::factory()->forTenant($this->tenant)->forTenant($secondTenant)->create();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ManageUsers::class);

    $page->mountTableAction('edit', $sharedUser);

    $warning = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($warning)->toContain("proprietà dell'account")
        ->and($warning)->toContain('tutti i saloni');
});

test('the edit modal does not warn about the account-wide role for a mono-tenant user', function () {
    $monoUser = User::factory()->forTenant($this->tenant)->create();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ManageUsers::class);

    $page->mountTableAction('edit', $monoUser);

    expect($page->instance()->getMountedAction()?->getModalDescription())->toBeNull();
});

test('creating a user announces the magic link and no role warning', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ManageUsers::class);

    $page->mountAction('create');

    $description = (string) $page->instance()->getMountedAction()?->getModalDescription();

    expect($description)->toBe("Verrà inviato un link di accesso all'indirizzo email dell'utente.");
});
