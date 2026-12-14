<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pets\Widgets;

use App\Models\Pet;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;

class PetStats extends BaseWidget
{
    public ?Model $record = null;

    /** @var int | array<string, ?int> | null */
    protected int|array|null $columns = 2;

    // Appointments are booked from page-level actions outside this
    // component (the booking slide-over on the same page): without the
    // listener the counters would stay stale after a booking.
    protected $listeners = ['appointment-created' => '$refresh'];

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        /** @var Pet $pet */
        $pet = $this->record->loadCount('appointments')->loadSum('treatments', 'final_price');

        $totalSpendCents = (int) ($pet->treatments_sum_final_price ?? 0);

        return [
            Stat::make('Spesa totale', Money::formatCents($totalSpendCents)),
            Stat::make('Appuntamenti', (string) $pet->appointments_count),
        ];
    }
}
