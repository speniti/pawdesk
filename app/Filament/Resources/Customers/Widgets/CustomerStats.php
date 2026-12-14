<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Widgets;

use App\Models\Customer;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;

class CustomerStats extends BaseWidget
{
    public ?Model $record = null;

    // Appointments are booked from page-level actions outside this
    // component (the booking slide-over on the same page): without the
    // listener the counters would stay stale after a booking.
    protected $listeners = ['appointment-created' => '$refresh'];

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        /** @var Customer $customer */
        $customer = $this->record->loadCount(['appointments', 'pets'])->loadSum('treatments', 'final_price');

        $totalSpendCents = (int) ($customer->treatments_sum_final_price ?? 0);

        return [
            Stat::make('Spesa totale', Money::formatCents($totalSpendCents)),
            Stat::make('Appuntamenti', (string) $customer->appointments_count),
            Stat::make('Pets', (string) $customer->pets_count),
        ];
    }
}
