<?php

declare(strict_types=1);

use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('validates duration_minutes must be greater than zero', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $service = Service::factory()->make(['duration_minutes' => 0]);

    Livewire::test(App\Filament\Resources\Services\Pages\CreateService::class)
        ->fillForm([
            'name' => $service->name,
            'duration_minutes' => 0,
            'base_price' => $service->base_price / 100, // Convert cents to euros
            'category' => $service->category,
            'status' => 'active',
        ])
        ->call('create')
        ->assertHasFormErrors(['duration_minutes' => 'min']);
});

test('validates base_price must be zero or positive', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $service = Service::factory()->make(['base_price' => -100]);

    Livewire::test(App\Filament\Resources\Services\Pages\CreateService::class)
        ->fillForm([
            'name' => $service->name,
            'duration_minutes' => $service->duration_minutes,
            'base_price' => -100,
            'category' => $service->category,
            'status' => 'active',
        ])
        ->call('create')
        ->assertHasFormErrors(['base_price' => 'min']);
});

test('validates duration_minutes cannot exceed 480 minutes', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $service = Service::factory()->make(['duration_minutes' => 481]);

    Livewire::test(App\Filament\Resources\Services\Pages\CreateService::class)
        ->fillForm([
            'name' => $service->name,
            'duration_minutes' => 481,
            'base_price' => $service->base_price / 100,
            'category' => $service->category,
            'status' => 'active',
        ])
        ->call('create')
        ->assertHasFormErrors(['duration_minutes' => 'max']);
});

test('a zero base price stays visible when editing the service', function () {
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 0,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Confronto STRICT: assertEquals loose considererebbe null == 0.0 veri e
    // il bug del falsy passerebbe inosservato.
    $page = Livewire::test(App\Filament\Resources\Services\Pages\EditService::class, ['record' => $service->id]);

    assert($page->instance() instanceof App\Filament\Resources\Services\Pages\EditService);

    $state = $page->instance()->getSchema('form')
        ?->getFlatComponents(withActions: false, withHidden: true)['base_price']
        ?->getState();

    expect($state)->toBe(0.0);
});
