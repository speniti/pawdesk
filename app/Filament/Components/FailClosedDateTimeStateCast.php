<?php

declare(strict_types=1);

namespace App\Filament\Components;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Throwable;

/**
 * Wrapper fail-closed del DateTimeStateCast del vendor (#325): get() e set()
 * non lanciano — uno state datetime non interpretabile (request craftata su
 * un campo live, sulla validazione o sul page load dei filtri persistiti)
 * degrada a null invece di una 500. Il vendor protegge set() (cattura
 * InvalidFormatException → null) ma lascia get() senza rete: Carbon::parse
 * diretto su qualunque non-blank non-Carbon (DateTimeStateCast.php:25). I
 * percorsi che esercitano get() sono fuori dal controllo app: il run-id degli
 * hook afterStateUpdated (HasState::callAfterStateUpdatedHooks,
 * md5(json_encode(getState()))) e la lettura delle regole cross-field
 * (afterOrEqual) — con il wrapper tornano null e la superficie procede con
 * il contratto fail-closed (campo richiesto che non valida, ricalcolo
 * skippato, filtro ignorato), mai una 500.
 */
final class FailClosedDateTimeStateCast implements StateCast
{
    public function __construct(
        private readonly DateTimeStateCast $cast,
    ) {}

    public function get(mixed $state): mixed
    {
        try {
            return $this->cast->get($state);
        } catch (Throwable) {
            return null;
        }
    }

    public function set(mixed $state): mixed
    {
        try {
            return $this->cast->set($state);
        } catch (Throwable) {
            return null;
        }
    }
}
