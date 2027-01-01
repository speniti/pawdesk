<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Tables;

use App\Enums\AppointmentStatus;
use App\Filament\Components\FailClosedDatePicker;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Support\PeriodBound;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AppointmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('start_time')
                    ->label('Data')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('customer.full_name')
                    ->label('Cliente')
                    ->searchable(['first_name', 'last_name']),

                TextColumn::make('pet.name')
                    ->label('Animale')
                    ->searchable(),

                TextColumn::make('services.name')
                    ->label('Servizi')
                    ->badge()
                    // Un appuntamento può portare più servizi della Select
                    // multipla: oltre il terzo la lista si collassa per non
                    // ingrossare la riga (lista di ritrovamento, non scheda).
                    ->limitList(3)
                    ->placeholder('-'),

                TextColumn::make('status')
                    ->label('Stato')
                    ->badge()
                    ->sortable(),
            ])
            // Ordine deterministico (#251): data discendente con id come
            // tiebreak. La closure viene valutata DOPO l'eventuale sort
            // scelto dall'utente — che resta primario — e il vendor aggiunge
            // già il tiebreak finale, la ripetizione qui è esplicita per
            // leggibilità del contratto.
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('start_time')->orderByDesc('id'))
            // Il periodo e lo stato sono i filtri operativi della coda
            // "Richiesto" (#261): sopravvivono all'uscita dalla lista.
            ->persistFiltersInSession()
            ->filters([
                SelectFilter::make('status')
                    ->label('Stato')
                    ->options(AppointmentStatus::class),

                // La data dell'appuntamento è la timeline operativa del
                // salone: range che funziona con ciascun bound da solo.
                Filter::make('periodo')
                    ->label('Periodo')
                    ->form([
                        // Fail-closed (#326): lo state del filtro persiste in
                        // sessione e il fill al page-load attraversa il cast —
                        // col vendor un bound array craftato lancia
                        // ErrorException. La query/indicatori restano su
                        // PeriodBound (#263).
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

                        if ($dal !== null) {
                            $query->where('start_time', '>=', $dal->startOfDay());
                        }

                        if ($al !== null) {
                            $query->where('start_time', '<=', $al->endOfDay());
                        }

                        return $query;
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
            ])
            ->emptyStateHeading('Nessun appuntamento trovato')
            ->emptyStateDescription('Prova a rimuovere i filtri: gli appuntamenti si creano dal calendario o dal wizard prima visita.')
            ->emptyStateIcon(AppointmentResource::getNavigationIcon());
    }
}
