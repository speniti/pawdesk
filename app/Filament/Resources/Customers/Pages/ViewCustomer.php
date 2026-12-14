<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\Actions\BookAppointment;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Widgets\CustomerStats;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    protected function getHeaderActions(): array
    {
        // A primary, visible button (not folded into an action group):
        // booking from the customer context is the most frequent follow-up
        // to opening the page (roadmap UX M3).
        return [
            BookAppointment::make(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [CustomerStats::class];
    }
}
