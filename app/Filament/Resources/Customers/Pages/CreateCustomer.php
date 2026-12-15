<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Arr;
use Peniti\FilamentMapbox\Geocoder\AddressInfo;

/**
 * The classic customer creation form (ruling 2 on #240, 14/12/2026): the
 * customers page records anagraphic data only — the pet and the first
 * appointment belong to the first-visit wizard that the calendar toolbar
 * mounts (FirstVisitWizard). This is the pre-M4 page with one deliberate
 * addition: the address cast mirrors the wizard's crafted-request guard
 * (is_array + Arr::only of the nine keys the AddressInfoSynth hydrate
 * applies), so the two creation surfaces cannot drift on that vector.
 */
class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (is_array($data['address'] ?? null) && $data['address'] !== []) {
            $data['address'] = (string) new AddressInfo(...Arr::only($data['address'], [
                'placeName', 'address', 'houseNumber', 'street',
                'postcode', 'place', 'region', 'country', 'coords',
            ]));
        } else {
            // A crafted non-array (or empty) value is dropped, not stored —
            // the same outcome the wizard's allowlist produces for its own
            // state path.
            unset($data['address']);
        }

        return $data;
    }
}
