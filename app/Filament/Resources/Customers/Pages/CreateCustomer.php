<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use App\Support\AddressState;
use Filament\Resources\Pages\CreateRecord;

/**
 * The classic customer creation form (ruling 2 on #240, 14/12/2026): the
 * customers page records anagraphic data only — the pet and the first
 * appointment belong to the first-visit wizard that the calendar toolbar
 * mounts (FirstVisitWizard). This is the pre-M4 page with one deliberate
 * addition: the address normalization goes through AddressState (the same
 * source the form rule validates with), in the structured-only variant
 * shared with the wizard — a string in the state is forged, because the
 * geocoder selects in structured mode — so the two creation surfaces
 * cannot drift on that vector.
 */
class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // L'allowlist e la stringificazione vivono in AddressState, la
        // stessa fonte della rule del form (#279): uno state craftato
        // degrada a null, mai a QueryException o junk-write json-encoded.
        // Variante structured-only: alla creazione una stringa nello state
        // è forged (il geocoder seleziona in structured) — pin del test
        // "crafted-request guard" in FirstVisitWizardActionTest.
        $data['address'] = AddressState::stringifyStructured($data['address'] ?? null);

        return $data;
    }
}
