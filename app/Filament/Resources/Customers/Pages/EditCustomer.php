<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\Actions\Communication;
use App\Filament\Resources\Customers\Actions\SendPrivacyPolicy;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Support\AddressState;
use App\Support\DeletionImpact;
use App\Support\PhoneNumber;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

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
        // Stessa normalizzazione del create (#279, AddressState): lo state
        // structured viene stringificato, uno state craftato degrada a
        // null — senza il guard, l'update json-encodava gli array in
        // silenzio nella colonna (junk-write, nessun 500: la QueryException
        // è solo all'INSERT).
        $data['address'] = AddressState::stringify($data['address'] ?? null);

        return $data;
    }
}
