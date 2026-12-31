<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\Actions\Communication;
use App\Filament\Resources\Customers\Actions\SendPrivacyPolicy;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Support\DeletionImpact;
use App\Support\PhoneNumber;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Peniti\FilamentMapbox\Geocoder\AddressInfo;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                SendPrivacyPolicy::make(),
                Communication::make(),
                // L'avviso informativo della #306: il operatore vede la
                // cascata (animali, appuntamenti, trattamenti) prima di
                // confermare — niente blocco, diritto all'oblio GDPR.
                DeleteAction::make()
                    ->modalDescription(fn (Customer $record): ?string => DeletionImpact::customerMessage($record)),
            ])
                ->label('Altre Azioni')
                ->hiddenLabel()
                ->tooltip('Altre Azioni')
                ->icon('heroicon-m-ellipsis-vertical'),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // The phone field is a country selector + national number pair
        // (#230): the stored E.164 number is split for display. An unknown
        // prefix empties the selector and keeps the number whole, so no
        // wrong prefix is ever shown.
        [$data['phone_country'], $data['phone']] = PhoneNumber::split($data['phone'] ?? null);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Stesso allowlist del geocoder di CreateCustomer (#279): lo state
        // structured (array scritto dal JS alla selezione) viene
        // stringificato invece di arrivare al model con una QueryException.
        // Il valore stringa — lo stato normale dell'edit — passa invariato.
        if (is_array($data['address'] ?? null) && $data['address'] !== []) {
            $data['address'] = (string) new AddressInfo(...Arr::only($data['address'], [
                'placeName', 'address', 'houseNumber', 'street',
                'postcode', 'place', 'region', 'country', 'coords',
            ]));
        }

        return $data;
    }
}
