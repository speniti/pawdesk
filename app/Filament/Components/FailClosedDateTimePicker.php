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
 * path vendor che nessuna closure app attraversa. I picker dei form del
 * panel usano questa variante: il loro state è raggiungibile da hook live
 * (ricalcolo end_time), regole cross-field (afterOrEqual) e validazione —
 * tutti percorsi che leggono via getState() e non possono intercettare il
 * Throwable del cast di default.
 */
final class FailClosedDateTimePicker extends DateTimePicker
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
