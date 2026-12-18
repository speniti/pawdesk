<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class TenantRevenue
{
    /** @var array<int, int|null> */
    protected array $firstYearCache = [];

    /** @var array<int, array<int, array<int, int>>> */
    protected array $monthlyCache = [];

    /** Year of the tenant's earliest treatment, or null with no history. */
    public function firstTreatmentYear(Tenant $tenant): ?int
    {
        if (array_key_exists($tenant->id, $this->firstYearCache)) {
            return $this->firstYearCache[$tenant->id];
        }

        $first = $tenant->treatments()->min('created_at');

        return $this->firstYearCache[$tenant->id] = $first !== null ? Carbon::parse($first)->year : null;
    }

    /**
     * Revenue in cents for each month (keys 1-12) of the given year. Months
     * without treatments are zero, so charts always render 12 points.
     *
     * @return array<int, int>
     */
    public function monthlyForYear(Tenant $tenant, int $year): array
    {
        if (isset($this->monthlyCache[$tenant->id][$year])) {
            return $this->monthlyCache[$tenant->id][$year];
        }

        $treatments = $tenant->treatments()
            ->whereBetween('created_at', [Carbon::create($year)->startOfYear(), Carbon::create($year)->endOfYear()])
            ->get(['final_price', 'created_at']);

        $monthly = array_fill(1, 12, 0);

        foreach ($treatments as $treatment) {
            $monthly[$treatment->created_at->month] += $treatment->final_price;
        }

        return $this->monthlyCache[$tenant->id][$year] = $monthly;
    }

    /**
     * The year the revenue page should report on: the requested one when it
     * is a real year within the tenant's history, otherwise the current
     * year. The value travels through Livewire (page filters, query string)
     * and is client-manipulable, so it never reaches a query unvalidated.
     *
     * Deviazione dalla checklist dell'issue #259 (che proponeva un helper in
     * App\Support): la normalizzazione vive qui perché è logica di dominio
     * tenant-scoped che dipende da firstTreatmentYear — stessa casa e stessa
     * cache delle altre query di fatturato — mentre App\Support ospita
     * builder puri senza I/O (Money, RevenueCsv).
     */
    public function resolveYear(Tenant $tenant, mixed $year): int
    {
        $requested = is_int($year) ? $year : (is_string($year) && ctype_digit($year) ? (int) $year : null);

        $currentYear = now()->year;
        $firstYear = $this->firstTreatmentYear($tenant) ?? $currentYear;

        if ($requested !== null && $requested >= $firstYear && $requested <= $currentYear) {
            return $requested;
        }

        return $currentYear;
    }

    /** Revenue in cents between the two bounds, inclusive. */
    public function totalBetween(Tenant $tenant, CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) $tenant->treatments()
            ->whereBetween('created_at', [$from, $to])
            ->sum('final_price');
    }

    public function totalForYear(Tenant $tenant, int $year): int
    {
        return array_sum($this->monthlyForYear($tenant, $year));
    }
}
