<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Tables;

use App\Enums\PreferredChannel;
use App\Filament\Resources\Customers\Actions\BookAppointment;
use App\Filament\Resources\Customers\Actions\FirstVisitWizard;
use App\Filament\Resources\Customers\CustomerResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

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
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ])
            ->emptyStateHeading('Nessun cliente trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri oppure creane uno nuovo.')
            ->emptyStateIcon(CustomerResource::getNavigationIcon())
            // The wizard, not the create page action: the page is gone
            // (rework ruling on #240, 14/12/2026) and the empty table is
            // exactly the "first client of a new salon" case the wizard
            // exists for.
            ->emptyStateActions([FirstVisitWizard::make()]);
    }
}
