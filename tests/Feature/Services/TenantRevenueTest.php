<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Services\TenantRevenue;
use Illuminate\Support\Carbon;

beforeEach(function () {
    // Pin the clock: resolveYear() accetta solo anni fino ad "oggi".
    Carbon::setTestNow('2026-06-15 10:00');

    $this->tenant = Tenant::factory()->create();
    $this->service = app(TenantRevenue::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function revenueTreatment(Tenant $tenant, string $createdAt, int $finalPrice): Treatment
{
    $appointment = Appointment::factory()->forTenant($tenant)->create();

    return Treatment::factory()->forAppointment($appointment)
        ->create(['final_price' => $finalPrice, 'created_at' => Carbon::parse($createdAt)]);
}

test('aggregates monthly revenue for a year with zero-filled gaps', function () {
    revenueTreatment($this->tenant, '2026-01-10 10:00', 4500);
    revenueTreatment($this->tenant, '2026-01-20 10:00', 3000);
    revenueTreatment($this->tenant, '2026-03-05 10:00', 5000);

    $monthly = $this->service->monthlyForYear($this->tenant, 2026);

    expect($monthly)->toHaveCount(12)
        ->and($monthly[1])->toBe(7500)
        ->and($monthly[2])->toBe(0)
        ->and($monthly[3])->toBe(5000)
        ->and(array_sum($monthly))->toBe($this->service->totalForYear($this->tenant, 2026))
        ->and($this->service->totalForYear($this->tenant, 2026))->toBe(12500);
});

test('totals revenue between two dates', function () {
    revenueTreatment($this->tenant, '2026-02-01 00:00', 1000);
    revenueTreatment($this->tenant, '2026-04-30 23:59', 2000);
    revenueTreatment($this->tenant, '2026-06-15 12:00', 4000);

    $total = $this->service->totalBetween(
        $this->tenant,
        Carbon::parse('2026-02-01')->startOfDay(),
        Carbon::parse('2026-04-30')->endOfDay(),
    );

    expect($total)->toBe(3000);
});

test('ignores treatments of other tenants', function () {
    $otherTenant = Tenant::factory()->create();

    revenueTreatment($this->tenant, '2026-05-10 10:00', 1000);
    revenueTreatment($otherTenant, '2026-05-11 10:00', 9999);

    expect($this->service->totalForYear($this->tenant, 2026))->toBe(1000);
});

test('resolves the first treatment year scoped to the tenant', function () {
    revenueTreatment($this->tenant, '2024-03-10 10:00', 1000);
    revenueTreatment($this->tenant, '2025-03-10 10:00', 1000);

    expect($this->service->firstTreatmentYear($this->tenant))->toBe(2024)
        // Un salone senza storico non eredita gli anni degli altri.
        ->and($this->service->firstTreatmentYear(Tenant::factory()->create()))->toBeNull();
});

test('resolveYear keeps an in-range year and falls back to the current one', function () {
    revenueTreatment($this->tenant, '2024-03-10 10:00', 1000);

    expect($this->service->resolveYear($this->tenant, 2025))->toBe(2025)
        // Il valore arriva come stringa dal query string (?filters[year]=…).
        ->and($this->service->resolveYear($this->tenant, '2025'))->toBe(2025)
        ->and($this->service->resolveYear($this->tenant, null))->toBe(2026)
        // Payload Livewire manipolato: fuori dal range disponibile → anno corrente.
        ->and($this->service->resolveYear($this->tenant, ['crafted']))->toBe(2026)
        ->and($this->service->resolveYear($this->tenant, 2003))->toBe(2026)
        ->and($this->service->resolveYear($this->tenant, 2099))->toBe(2026)
        // Stringhe fuori range o malformate: nessun cast permissivo deve
        // trasformare '2025abc' in 2025.
        ->and($this->service->resolveYear($this->tenant, '9999'))->toBe(2026)
        ->and($this->service->resolveYear($this->tenant, '2025abc'))->toBe(2026);
});
