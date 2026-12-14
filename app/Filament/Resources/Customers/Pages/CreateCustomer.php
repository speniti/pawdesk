<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\CreateRecord;
use Peniti\FilamentMapbox\Geocoder\AddressInfo;

/**
 * The classic customer creation form (ruling 2 on #240, 14/12/2026): the
 * customers page records anagraphic data only — the pet and the first
 * appointment belong to the first-visit wizard that the calendar toolbar
 * mounts (FirstVisitWizard). This is the exact pre-M4 page: the wizard
 * experience stays on the surface where the first visit actually happens.
 */
class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! empty($data['address'])) {
            $data['address'] = (string) new AddressInfo(...$data['address']);
        }

        return $data;
    }
}
