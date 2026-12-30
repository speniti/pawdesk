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
use Illuminate\Database\QueryException;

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
                        try {
                            return ServiceDeletionGuard::delete($record, function (int $appointmentCount): void {
                                Notification::make()
                                    ->title('Servizio con appuntamenti nello storico')
                                    ->body(ServiceDeletionGuard::blockedMessage($appointmentCount))
                                    ->danger()
                                    ->send();
                            });
                        } catch (QueryException $exception) {
                            // La race della #303: una prenotazione è atterrata
                            // tra il count della guard e la delete — il restrict
                            // del database (#246) ha bloccato la cancellazione.
                            // Il rollback preserva sia il servizio sia la
                            // prenotazione; l'operatore riceve la spiegazione.
                            // Il catch copre tutte le QueryException (anche un
                            // guasto DB non-race): report() lascia a ops la
                            // telemetria per il triage, come nel bulk.
                            report($exception);

                            Notification::make()
                                ->title('Il servizio ha preso appuntamenti nel frattempo')
                                ->body(ServiceDeletionGuard::raceMessage())
                                ->danger()
                                ->send();

                            return false;
                        }
                    }),
            ])
                ->label('Altre Azioni')
                ->hiddenLabel()
                ->tooltip('Altre Azioni')
                ->icon('heroicon-m-ellipsis-vertical'),
        ];
    }
}
