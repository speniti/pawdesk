<?php

declare(strict_types=1);

use App\Enums\Coat;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\PetsRelationManager;
use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Filament\Resources\Pets\Pages\ListPets;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the customer relation manager create action attaches the pet to the owner', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(PetsRelationManager::class, [
        'ownerRecord' => $customer,
        'pageClass' => ViewCustomer::class,
    ])
        // The browser mounts table header actions with the table context:
        // without it the action stack cannot resolve across requests.
        ->mountAction(TestAction::make('create')->table(true))
        ->fillForm([
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'breed' => 'Barboncino mix',
            'sex' => 'unknown',
            'size' => Size::Medium->value,
            'coat' => Coat::Long->value,
        ])
        ->callMountedAction();

    $pet = Pet::query()->where('name', 'Fido')->first();

    expect($pet)
        ->not->toBeNull()
        ->name->toBe('Fido')
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->breed->toBe('Barboncino mix')
        ->coat->value->toBe(Coat::Long->value);
});

test('the relation manager modal asks exactly for the essential fields and the coat', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(PetsRelationManager::class, [
        'ownerRecord' => $customer,
        'pageClass' => ViewCustomer::class,
    ])
        ->mountAction(TestAction::make('create')->table(true));

    foreach (['name', 'species', 'breed', 'sex', 'size', 'coat'] as $field) {
        $component->assertFormFieldExists($field);
    }

    // The owner is deliberately absent from the modal: it is attached
    // server-side from the manager's relationship, never picked by the
    // operator (and never injectable through the form state).
    $instance = $component->instance();
    assert($instance instanceof PetsRelationManager);

    $schemaFieldPaths = Closure::bind(function (PetsRelationManager $manager): array {
        $schema = $manager->getMountedActionSchema();

        return collect($schema?->getComponents() ?? [])
            ->map(fn ($component) => $component->getStatePath())
            ->filter()
            ->map(fn ($path) => str($path)->afterLast('.')->toString())
            ->all();
    }, null, PetsRelationManager::class)($instance);

    expect($schemaFieldPaths)->toContain('name', 'species', 'breed', 'sex', 'size', 'coat')
        ->and($schemaFieldPaths)->not->toContain('customer_id');
});

test('the relation manager offers the create action in the table header and empty state', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $table = Livewire::test(PetsRelationManager::class, [
        'ownerRecord' => $customer,
        'pageClass' => ViewCustomer::class,
    ])->instance()->getTable();

    $actionNames = fn (array $actions) => collect($actions)->map(fn ($action) => $action->getName());

    expect($actionNames($table->getHeaderActions()))->toContain('create')
        ->and($actionNames($table->getEmptyStateActions()))->toContain('create');
});

test('the create pet page redirects to the owner after creation', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreatePet::class)
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'name' => 'Rex',
            'species' => Species::Dog->value,
            'sex' => 'unknown',
            'size' => Size::Small->value,
        ])
        ->call('create')
        ->assertNotified()
        ->assertRedirect(CustomerResource::getUrl('view', ['record' => $customer]));

    $pet = Pet::query()->where('name', 'Rex')->first();

    expect($pet)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id);
});

test('the customers and pets lists offer the create action in the empty state', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Both lists keep their plain create action in the empty state (ruling
    // 2 on #240: the customers page records anagraphic data only; the
    // first-visit wizard lives on the calendar toolbar).
    foreach ([Livewire::test(ListCustomers::class), Livewire::test(ListPets::class)] as $livewire) {
        $emptyStateActionNames = collect($livewire->instance()->getTable()->getEmptyStateActions())
            ->map(fn ($action) => $action->getName());

        expect($emptyStateActionNames)->toContain('create');
    }
});

test('the customers list create action does not offer creating another record', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListCustomers::class)->instance();
    assert($page instanceof ListCustomers);

    $headerActions = Closure::bind(
        fn (ListCustomers $customersPage): array => $customersPage->getHeaderActions(),
        null,
        ListCustomers::class,
    )($page);

    $createAction = collect($headerActions)
        ->first(fn ($action) => $action instanceof CreateAction);

    assert($createAction instanceof CreateAction);

    expect($createAction)
        ->not->toBeNull()
        ->canCreateAnother()->toBeFalse();
});
