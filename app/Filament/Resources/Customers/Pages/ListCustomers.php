<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\Actions\FirstVisitWizard;
use App\Filament\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        // The wizard replaces the plain create page entirely (rework ruling
        // on #240, 14/12/2026): the same action also mounts from the
        // calendar toolbar, and "solo anagrafica" is its declared first
        // outcome — not a degraded wizard run.
        return [FirstVisitWizard::make()];
    }
}
