<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pets\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Pets\PetResource;
use App\Models\Pet;
use Filament\Resources\Pages\CreateRecord;

class CreatePet extends CreateRecord
{
    protected static string $resource = PetResource::class;

    /**
     * The pet belongs to the owner's story, not to the pets registry: go
     * back to the customer page the operator is working on instead of the
     * pet's own view. The registry keeps the resource default if the
     * owner is unreachable.
     */
    protected function getRedirectUrl(): string
    {
        $pet = $this->getRecord();
        assert($pet instanceof Pet);

        $customer = $pet->customer;

        if ($customer !== null && CustomerResource::canView($customer)) {
            return CustomerResource::getUrl('view', ['record' => $customer]);
        }

        return parent::getRedirectUrl();
    }
}
