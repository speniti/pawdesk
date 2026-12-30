<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Tables;

use App\Enums\PreferredChannel;
use App\Filament\Resources\Customers\Actions\BookAppointment;
use App\Filament\Resources\Customers\CustomerResource;
use App\Support\DeletionImpact;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')
                    ->label('Nome completo')
                    ->searchable(['first_name', 'last_name'])
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('first_name', $direction)),

                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('phone')
                    ->label('Telefono')
                    ->searchable(),

                TextColumn::make('preferred_channel')
                    ->label('Canale preferito')
                    ->badge()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Creato il')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->persistFiltersInSession()
            ->filters([
                SelectFilter::make('preferred_channel')
                    ->label('Canale preferito')
                    ->options(PreferredChannel::class),

                Filter::make('without_appointments')
                    ->label('Senza appuntamenti')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereDoesntHave('appointments')),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    BookAppointment::make(),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->toolbarActions([
                // authorizeIndividualRecords (#299): same discipline as
                // UsersTable and ServicesTable — the per-record
                // CustomerPolicy::delete is enforced on top of the
                // tenant-scoped table query instead of relying on the
                // bulk-action-level fallback.
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords()
                        // L'avviso informativo della #306: quante selezioni
                        // portano animali o storico che la cascata eliminerà.
                        ->modalDescription(fn (EloquentCollection|Collection|LazyCollection $records): ?string => DeletionImpact::customerBulkMessage($records)),
                ]),
            ])
            ->emptyStateHeading('Nessun cliente trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri oppure creane uno nuovo.')
            ->emptyStateIcon(CustomerResource::getNavigationIcon())
            // Same container as the list header (ruling 2 on #240): the
            // customers page records anagraphic data only.
            ->emptyStateActions([CreateAction::make()->label('Nuovo cliente')]);
    }
}
