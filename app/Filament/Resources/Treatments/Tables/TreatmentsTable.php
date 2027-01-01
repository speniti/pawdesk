<?php

declare(strict_types=1);

namespace App\Filament\Resources\Treatments\Tables;

use App\Filament\Components\FailClosedDatePicker;
use App\Filament\Resources\Treatments\TreatmentResource;
use App\Models\Customer;
use App\Support\Money;
use App\Support\PeriodBound;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TreatmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('appointment.start_time')
                    ->label('Data')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('pet.name')
                    ->label('Animale')
                    ->searchable(),

                TextColumn::make('customer.full_name')
                    ->label('Cliente')
                    ->searchable(['first_name', 'last_name']),

                TextColumn::make('actual_duration_minutes')
                    ->label('Durata effettiva')
                    ->suffix(' min'),

                TextColumn::make('final_price')
                    ->label('Prezzo finale')
                    ->formatStateUsing(fn (int $state): string => Money::formatCents($state))
                    ->sortable(),

                IconColumn::make('visible_to_customer')
                    ->label('Visibile al cliente')
                    ->boolean(),
            ])
            ->defaultSort('appointment.start_time', 'desc')
            // Il periodo è il filtro operativo del salone (#251): sopravvive
            // all'uscita dalla lista invece di azzerarsi a ogni visita.
            ->persistFiltersInSession()
            ->filters([
                // The appointment date is the operational timeline a groomer
                // browses: range filter working with either bound alone.
                Filter::make('periodo')
                    ->label('Periodo')
                    ->form([
                        // Fail-closed (#326): come sulla lista appuntamenti —
                        // il fill al page-load dello state persistito
                        // attraversa il cast.
                        FailClosedDatePicker::make('dal')
                            ->label('Dal'),
                        FailClosedDatePicker::make('al')
                            ->label('Al'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        // I bound passano da PeriodBound (#263): lo state
                        // Livewire è input forgiabile e un bound non
                        // interpretabile degrada a null — ignorato come il
                        // ramo blank, mai InvalidFormatException o TypeError.
                        $dal = PeriodBound::parse($data['dal'] ?? null);
                        $al = PeriodBound::parse($data['al'] ?? null);

                        if ($dal === null && $al === null) {
                            return $query;
                        }

                        return $query->whereHas('appointment', function (Builder $appointment) use ($dal, $al): void {
                            if ($dal !== null) {
                                $appointment->where('start_time', '>=', $dal->startOfDay());
                            }

                            if ($al !== null) {
                                $appointment->where('start_time', '<=', $al->endOfDay());
                            }
                        });
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        $dal = PeriodBound::parse($data['dal'] ?? null);
                        $al = PeriodBound::parse($data['al'] ?? null);

                        if ($dal !== null) {
                            $indicators[] = 'Dal '.$dal->format('d/m/Y');
                        }

                        if ($al !== null) {
                            $indicators[] = 'Al '.$al->format('d/m/Y');
                        }

                        return $indicators;
                    }),

                // Relationship options are pinned to the current tenant
                // explicitly: the filter query bypasses the resource-level
                // scoping, and the tenant posture must not depend on Filament
                // defaults (see #93).
                SelectFilter::make('cliente')
                    ->label('Cliente')
                    ->relationship(
                        'customer',
                        'last_name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->whereBelongsTo(Filament::getTenant()),
                    )
                    ->getOptionLabelFromRecordUsing(
                        // Ordered and searched by last_name (indexed column),
                        // but labelled like every other surface shows it.
                        fn (Customer $record): string => "{$record->last_name} {$record->first_name}",
                    )
                    ->searchable()
                    ->preload(),

                SelectFilter::make('animale')
                    ->label('Animale')
                    ->relationship(
                        'pet',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->whereBelongsTo(Filament::getTenant()),
                    )
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('visible_to_customer')
                    ->label('Visibile al cliente'),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->emptyStateHeading('Nessun trattamento trovato')
            ->emptyStateDescription('I trattamenti vengono generati automaticamente al completamento degli appuntamenti.')
            ->emptyStateIcon(TreatmentResource::getNavigationIcon());
    }
}
