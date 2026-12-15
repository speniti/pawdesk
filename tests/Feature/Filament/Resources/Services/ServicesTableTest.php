<?php

declare(strict_types=1);

use App\Enums\ServiceStatus;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

it('shows only active services by default', function () {
    Service::factory()->count(3)->create([
        'status' => ServiceStatus::Active,
        'tenant_id' => $this->tenant->id,
    ]);
    Service::factory()->count(2)->create([
        'status' => ServiceStatus::Archived,
        'tenant_id' => $this->tenant->id,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListServices::class)
        ->assertCanSeeTableRecords(Service::where('status', ServiceStatus::Active)->get())
        ->assertCountTableRecords(3);
});

test('services sort by category then name, with the user sort on top', function () {
    $groomingZeta = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category' => 'grooming',
        'name' => 'Zeta',
    ]);
    $groomingAlpha = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category' => 'grooming',
        'name' => 'Alpha',
    ]);
    $bathMela = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category' => 'bath',
        'name' => 'Mela',
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $page = Livewire::test(ListServices::class);

    assert($page->instance() instanceof ListServices);

    // Default: categoria è primaria, nome tiebreak.
    $ordered = $page->instance()->getFilteredSortedTableQuery()->pluck('name')->all();

    expect($ordered)->toBe(['Mela', 'Alpha', 'Zeta']);

    // Il sort scelto dall'utente resta primario (review #251: la versione
    // modifyQueryUsing lo soffocava ordinando sempre per nome).
    $page->sortTable('name', 'desc');

    $ordered = $page->instance()->getFilteredSortedTableQuery()->pluck('name')->all();

    expect($ordered)->toBe(['Zeta', 'Mela', 'Alpha']);
});
