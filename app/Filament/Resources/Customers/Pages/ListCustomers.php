<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        // The customers page records anagraphic data only (ruling 2 on
        // #240, 14/12/2026): the plain create form is the right container
        // here, while the first-visit wizard stays on the calendar toolbar.
        return [CreateAction::make()->label('Nuovo cliente')->createAnother(false)];
    }
}
