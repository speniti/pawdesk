<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\Tables;

use App\Enums\Coat;
use App\Enums\ServiceCategory;
use App\Enums\ServiceStatus;
use App\Filament\Resources\Services\ServiceResource;
use App\Support\Money;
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
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ])
            ->emptyStateHeading('Nessun servizio trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri oppure creane uno nuovo.')
            ->emptyStateIcon(ServiceResource::getNavigationIcon());
    }
}
