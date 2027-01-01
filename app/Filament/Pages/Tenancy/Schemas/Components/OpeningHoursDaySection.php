<?php

declare(strict_types=1);

namespace App\Filament\Pages\Tenancy\Schemas\Components;

use App\Filament\Components\FailClosedTimePicker;
use App\Support\PeriodBound;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Schemas\Components\Section;

class OpeningHoursDaySection
{
    public static function make(string $key, string $label): Section
    {
        return Section::make($label)
            ->collapsed()
            ->schema([
                Repeater::make("opening_hours.$key")
                    ->label($label)
                    ->hiddenLabel()
                    ->live()
                    ->table([
                        TableColumn::make('Apertura')->markAsRequired(),
                        TableColumn::make('Chiusura')->markAsRequired(),
                    ])
                    ->compact()
                    ->schema([
                        // Fail-closed (#328): il Repeater è live e il run-id
                        // degli hook legge getState() di questi campi — col
                        // cast vendor uno state craftato lancia TypeError.
                        FailClosedTimePicker::make('open')
                            ->label('Apertura')
                            ->required()
                            ->seconds(false)
                            ->format('H:i')
                            ->rule(self::timeRule()),

                        FailClosedTimePicker::make('close')
                            ->label('Chiusura')
                            ->required()
                            ->seconds(false)
                            ->format('H:i')
                            ->after('open')
                            ->rule(self::timeRule()),
                    ])
                    ->addActionLabel('Aggiungi fascia oraria')
                    ->reorderable(false),
            ])
            ->columns(1);
    }

    /**
     * Il TimePicker non porta la regola date del vendor (hasDate false) e la
     * required passa su un array non vuoto: senza questa regola il valore
     * craftato degraderebbe a null in dehydration e scriverebbe una fascia
     * oraria rotta invece di bloccare il salvataggio. Il parse fail-closed è
     * PeriodBound, la stessa fonte di filtri e booking (#263, #325).
     */
    private static function timeRule(): Closure
    {
        return static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
            if (! blank($value) && PeriodBound::parse($value) === null) {
                $fail('L\'orario non è valido.');
            }
        };
    }
}
