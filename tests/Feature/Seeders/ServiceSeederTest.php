<?php

declare(strict_types=1);

use App\Models\Service;
use App\Models\Tenant;
use Database\Seeders\ServiceSeeder;

test('the service seeder seeds the seven demo services into the given tenant', function () {
    // #213: il seeder passava tenant_id al mass assignment (fuori dal
    // Fillable del Service, convenzione tenancy corretta) e l'INSERT
    // violava il NOT NULL. L'assegnazione passa dalla relazione.
    $tenant = Tenant::factory()->create();

    $services = resolve(ServiceSeeder::class)->run($tenant);

    expect($services)->toHaveCount(7)
        ->and(Service::where('tenant_id', $tenant->id)->count())->toBe(7)
        ->and($services['bagnetto']->base_price)->toBe(2500);

    // I nomi sono il contratto consumato da AppointmentSeeder/DatabaseSeeder:
    // un drift silenzioso su uno di loro non deve passare inosservato.
    expect(collect($services)->keys()->all())->toEqualCanonicalizing([
        'bagnetto', 'toelettatura', 'taglio_unghie', 'pulizia_orecchie',
        'antiparassitario', 'deshedding', 'primo_cucciolo',
    ]);

    // Idempotenza (re-review r1): il secondo run non duplica — firstOrCreate
    // scoped alla relazione, il secondo run riporta gli stessi id.
    $secondRun = resolve(ServiceSeeder::class)->run($tenant);

    expect(Service::where('tenant_id', $tenant->id)->count())->toBe(7)
        ->and($secondRun['bagnetto']->is($services['bagnetto']))->toBeTrue();
});
