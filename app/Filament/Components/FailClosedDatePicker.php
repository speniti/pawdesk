<?php

declare(strict_types=1);

namespace App\Filament\Components;

/**
 * Il DatePicker con lo StateCast fail-closed (#325): la stessa relazione che
 * lega il DatePicker vendor al DateTimePicker (hasTime() → false), con il
 * cast wrappato — su input legittimo si comporta identicamente al DatePicker
 * vendor (format Y-m-d, nessun input ora, cast timezone null), su state non
 * interpretabile degrada a null invece di 500are (vedi
 * FailClosedDateTimeStateCast).
 */
final class FailClosedDatePicker extends FailClosedDateTimePicker
{
    public function hasTime(): bool
    {
        return false;
    }
}
