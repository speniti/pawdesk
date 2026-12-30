<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\Tables;

use App\Enums\Coat;
use App\Enums\ServiceCategory;
use App\Enums\ServiceStatus;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Support\Money;
use App\Support\ServiceDeletionGuard;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

class ServicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable()
                    ->description(fn ($record): ?string => $record->description)
                    ->wrap(),

                TextColumn::make('category')
                    ->label('Categoria')
                    ->badge()
                    ->color(fn (ServiceCategory $state): string => $state->getColor())
                    ->searchable()
                    ->sortable(),

                TextColumn::make('duration_minutes')
                    ->label('Durata')
                    ->formatStateUsing(fn ($state): string => "{$state} min")
                    ->sortable(),

                TextColumn::make('base_price')
                    ->label('Prezzo base')
                    ->sortable()
                    ->formatStateUsing(fn (int $state): string => Money::formatCents($state))
                    ->alignment('right'),

                TextColumn::make('coat')
                    ->label('Manto')
                    ->sortable()
                    ->searchable()
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?Coat $state): ?string => $state?->getLabel())
                    ->placeholder('-'),

                TextColumn::make('status')
                    ->label('Stato')
                    ->badge()
                    ->color(fn (ServiceStatus $state): string => $state->getColor()),
            ])
            // Ordine deterministico (#251): categoria poi nome. La closure
            // viene valutata DOPO l'eventuale sort scelto dall'utente — che
            // resta primario — e il vendor aggiunge già id come ultimo
            // tiebreak (CanSortRecords::hasDefaultKeySort).
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('category')->orderBy('name'))
            ->filters([
                SelectFilter::make('category')
                    ->label('Categoria')
                    ->options(ServiceCategory::class),

                SelectFilter::make('coat')
                    ->label('Manto')
                    ->options(Coat::class)
                    ->placeholder('Tutti'),

                SelectFilter::make('status')
                    ->label('Stato')
                    ->options(ServiceStatus::class)
                    ->default(ServiceStatus::Active),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->toolbarActions([
                // The guard (#244) blocks the delete for services with
                // appointment history: the modal announces the skipped ones
                // upfront, the failure notification summarizes them after.
                BulkActionGroup::make([
                    // authorizeIndividualRecords (#247): same discipline as
                    // UsersTable — the per-record ServicePolicy::delete is
                    // enforced on top of the tenant-scoped table query
                    // instead of relying on the bulk-action-level fallback.
                    // Consequence: $records in modalDescription (resolved
                    // via getIndividuallyAuthorizedSelectedRecords) is the
                    // AUTHORIZED subset, so the guard's skip announcement
                    // counts only records the user may delete — the modal
                    // evaluates the policy a second time by design.
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords()
                        ->modalDescription(function (EloquentCollection|Collection|LazyCollection $records): ?string {
                            $guardedCount = $records
                                ->filter(fn (Service $record): bool => ServiceDeletionGuard::hasAppointmentHistory($record))
                                ->count();

                            if ($guardedCount === 0) {
                                return null;
                            }

                            return trans_choice(
                                ':count servizio selezionato ha appuntamenti nello storico: verrà saltato, gli altri verranno eliminati.|:count servizi selezionati hanno appuntamenti nello storico: verranno saltati, gli altri verranno eliminati.',
                                $guardedCount,
                            );
                        })
                        ->using(function (DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void {
                            // Only the first exception reaches the error log,
                            // like the vendor default: a systematic failure
                            // on a large selection must not flood the tracker.
                            $isFirstException = true;

                            $records->each(function (Service $record) use ($action, &$isFirstException): void {
                                try {
                                    ServiceDeletionGuard::delete($record, function (int $appointmentCount) use ($action): void {
                                        $action->reportBulkProcessingFailure(
                                            'services_with_appointments',
                                            fn (int $count): string => trans_choice(
                                                ':count servizio ha appuntamenti nello storico e non è stato eliminato|:count servizi hanno appuntamenti nello storico e non sono stati eliminati',
                                                $count,
                                            ),
                                        );
                                    });
                                } catch (Throwable $exception) {
                                    $action->reportBulkProcessingFailure();

                                    if ($isFirstException) {
                                        report($exception);

                                        $isFirstException = false;
                                    }
                                }
                            });
                        }),
                ]),
            ])
            ->emptyStateHeading('Nessun servizio trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri oppure creane uno nuovo.')
            ->emptyStateIcon(ServiceResource::getNavigationIcon());
    }
}
