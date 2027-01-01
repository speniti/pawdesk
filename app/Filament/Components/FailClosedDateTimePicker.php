<?php

declare(strict_types=1);

namespace App\Filament\Components;

use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;

/**
 * Il DateTimePicker con lo StateCast fail-closed (#325): su input legittimo
 * si comporta identicamente al picker vendor, su state non interpretabile
 * degrada a null (vedi FailClosedDateTimeStateCast) invece di 500are nei
 * path vendor che nessuna closure app attraversa — il run-id degli hook
 * afterStateUpdated (legge getState prima di ogni closure), le letture $get
 * delle closure vicine, getOldState, il render parziale e la dehydratation
 * al salvataggio. I picker dei form del panel usano questa variante (le
 * superfici senza hook proprio — end_time, date_of_birth — sono comunque
 * lette da questi percorsi). Non final come il DateTimePicker vendor: la
 * relazione DatePicker→DateTimePicker è la via per i campi date-only
 * (FailClosedDatePicker).
 */
class FailClosedDateTimePicker extends DateTimePicker
{
    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return array_map(
            fn (StateCast $cast): StateCast => $cast instanceof DateTimeStateCast
                ? new FailClosedDateTimeStateCast($cast)
                : $cast,
            parent::getDefaultStateCasts(),
        );
    }
}
