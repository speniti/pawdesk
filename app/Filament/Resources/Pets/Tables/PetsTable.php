<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pets\Tables;

use App\Enums\Coat;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Resources\Pets\PetResource;
use App\Support\DeletionImpact;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class PetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('species')
                    ->label('Specie')
                    ->badge()
                    ->sortable(),

                TextColumn::make('breed')
                    ->label('Razza')
                    ->searchable(),

                TextColumn::make('size')
                    ->label('Taglia')
                    ->badge()
                    ->sortable(),

                TextColumn::make('customer.full_name')
                    ->label('Proprietario')
                    ->searchable(['first_name', 'last_name']),

                TextColumn::make('created_at')
                    ->label('Creato il')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('species')
                    ->label('Specie')
                    ->options(Species::class),

                SelectFilter::make('size')
                    ->label('Taglia')
                    ->options(Size::class),

                SelectFilter::make('coat')
                    ->label('Manto')
                    ->options(Coat::class),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->toolbarActions([
                // authorizeIndividualRecords (#299): same discipline as
                // UsersTable and ServicesTable — the per-record
                // PetPolicy::delete is enforced on top of the tenant-scoped
                // table query instead of relying on the bulk-action-level
                // fallback.
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords()
                        // L'avviso informativo della #306: quante selezioni
                        // portano appuntamenti o trattamenti nel loro storico.
                        ->modalDescription(fn (EloquentCollection|Collection|LazyCollection $records): ?string => DeletionImpact::petBulkMessage($records)),
                ]),
            ])
            ->emptyStateHeading('Nessun animale trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri oppure creane uno nuovo.')
            ->emptyStateIcon(PetResource::getNavigationIcon())
            ->emptyStateActions([CreateAction::make()->label('Nuovo pet')]);
    }
}
