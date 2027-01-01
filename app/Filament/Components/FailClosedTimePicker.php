<?php

declare(strict_types=1);

namespace App\Filament\Components;

/**
 * Il TimePicker con lo StateCast fail-closed (#328): la stessa relazione che
 * lega il TimePicker vendor al DateTimePicker (hasDate() → false), con il
 * cast wrappato — su input legittimo si comporta identicamente al TimePicker
 * vendor, su state non interpretabile degrada a null invece di 500are (vedi
 * FailClosedDateTimeStateCast).
 */
final class FailClosedTimePicker extends FailClosedDateTimePicker
{
    public function hasDate(): bool
    {
        return false;
    }
}
