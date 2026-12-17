<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\Pages;

use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Support\ServiceDeletionGuard;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditService extends EditRecord
{
    protected static string $resource = ServiceResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                // The guard (#244) blocks the delete when the service has
                // appointment history: the modal explains it upfront, the
                // danger notification restates it on the blocked attempt.
                DeleteAction::make()
                    ->modalDescription(function (Service $record): ?string {
                        $appointmentCount = $record->appointments()->count();

                        return $appointmentCount > 0
                            ? ServiceDeletionGuard::blockedMessage($appointmentCount)
                            : null;
                    })
                    ->using(function (Service $record): bool {
                        return ServiceDeletionGuard::delete($record, function (int $appointmentCount): void {
                            Notification::make()
                                ->title('Servizio con appuntamenti nello storico')
                                ->body(ServiceDeletionGuard::blockedMessage($appointmentCount))
                                ->danger()
                                ->send();
                        });
                    }),
            ])
                ->label('Altre Azioni')
                ->hiddenLabel()
                ->tooltip('Altre Azioni')
                ->icon('heroicon-m-ellipsis-vertical'),
        ];
    }
}
