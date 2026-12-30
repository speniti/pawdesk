<?php

declare(strict_types=1);

use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Filament\Resources\Pets\Pages\EditPet;
use App\Filament\Resources\Pets\Pages\ListPets;
use App\Filament\Resources\Pets\PetResource;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->staff = User::factory()->forTenant($this->tenant)->create();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);
});

test('user with access can view pet list', function (User $user) {
    actingAs($user);
    bootFilamentPanel($this->tenant);

    Livewire::test(ListPets::class)->assertOk();
})->with([
    'admin' => fn () => test()->admin,
    'staff' => fn () => test()->staff,
]);

test('user with access can view create pet page', function (User $user) {
    actingAs($user);
    bootFilamentPanel($this->tenant);

    Livewire::test(CreatePet::class)->assertOk();
})->with([
    'admin' => fn () => test()->admin,
    'staff' => fn () => test()->staff,
]);

test('user with access can view edit pet page', function (User $user) {
    actingAs($user);
    bootFilamentPanel($this->tenant);

    Livewire::test(EditPet::class, ['record' => $this->pet->id])->assertOk();
})->with([
    'admin' => fn () => test()->admin,
    'staff' => fn () => test()->staff,
]);

test('staff cannot update or delete pets of another tenant', function () {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $foreignPet = Pet::factory()->create([
        'customer_id' => $otherCustomer->id,
        'tenant_id' => $otherTenant->id,
    ]);

    actingAs($this->staff);
    bootFilamentPanel($this->tenant);

    // The foreign record genuinely exists outside the current tenancy scope.
    expect(Pet::withoutGlobalScopes()->findOrFail($foreignPet->id))
        ->tenant_id->toBe($otherTenant->id);

    expect($this->staff->can('view', $foreignPet))->toBeFalse()
        ->and($this->staff->can('update', $foreignPet))->toBeFalse()
        ->and($this->staff->can('delete', $foreignPet))->toBeFalse();
});

test('user with access can bulk delete pets in their tenant', function (User $user) {
    actingAs($user);
    bootFilamentPanel($this->tenant);

    // La #299: deleteAny era assente dalla policy e il helper Filament v5
    // consentiva il bulk per fallback quando la policy esiste ma manca il
    // metodo ("allow by accident"). Esplicita con la stessa disciplina di
    // ServicePolicy::deleteAny (#247): role + membership, niente fallback.
    expect($user->can('deleteAny', Pet::class))->toBeTrue();
})->with([
    'admin' => fn () => test()->admin,
    'staff' => fn () => test()->staff,
]);

test('the pets bulk delete authorizes each record individually', function () {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $foreignPet = Pet::factory()->create([
        'customer_id' => $otherCustomer->id,
        'tenant_id' => $otherTenant->id,
    ]);

    actingAs($this->staff);
    bootFilamentPanel($this->tenant);

    // Wire-level guarantee (#299), stessa disciplina di UsersTable e
    // ServicesTable (#247): il per-record delete policy è applicato sopra la
    // table query tenancy-scoped che già nasconde i record esterni.
    $page = Livewire::test(ListPets::class);
    $page->mountTableBulkAction('delete', [$this->pet, $foreignPet]);

    expect($page->instance()->getMountedAction()?->shouldAuthorizeIndividualRecords())->toBeTrue();

    Livewire::test(ListPets::class)
        ->callTableBulkAction('delete', [$this->pet, $foreignPet]);

    // Il foreign non è mai risolto dalla table query tenancy-scoped e resta
    // al suo posto; il proprio pet viene eliminato.
    expect(Pet::withoutGlobalScopes()->whereKey($foreignPet->id)->exists())->toBeTrue()
        ->and(Pet::withoutGlobalScopes()->whereKey($this->pet->id)->exists())->toBeFalse();
});

test('a non-member gains no abilities on another tenant panel', function (User $outsider) {
    actingAs($outsider);
    bootFilamentPanel($this->tenant);

    // The outsider has the right role but no membership in the booted
    // tenant: the policy must deny every ability on its own (#92), not
    // lean on the panel middleware having already kept them out.
    expect($outsider->can('viewAny', Pet::class))->toBeFalse()
        ->and($outsider->can('create', Pet::class))->toBeFalse()
        ->and($outsider->can('deleteAny', Pet::class))->toBeFalse()
        // Il percorso di superficie del bulk (non il Gate diretto): è qui
        // che viveva il fallback "allow by accident" della #299.
        ->and(PetResource::getDeleteAnyAuthorizationResponse()->denied())->toBeTrue()
        ->and($outsider->can('view', $this->pet))->toBeFalse()
        ->and($outsider->can('update', $this->pet))->toBeFalse()
        ->and($outsider->can('delete', $this->pet))->toBeFalse()
        ->and($outsider->can('restore', $this->pet))->toBeFalse()
        ->and($outsider->can('forceDelete', $this->pet))->toBeFalse();
})->with([
    'admin outsider' => fn () => User::factory()->admin()->forTenant(Tenant::factory()->create())->create(),
    'staff outsider' => fn () => User::factory()->forTenant(Tenant::factory()->create())->create(),
]);
