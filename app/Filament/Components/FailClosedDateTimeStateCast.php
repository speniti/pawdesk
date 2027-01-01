<?php

declare(strict_types=1);

namespace App\Filament\Components;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Throwable;

/**
 * Wrapper fail-closed del DateTimeStateCast del vendor (#325): get() e set()
 * non lanciano — uno state datetime non interpretabile (request craftata)
 * degrada a null invece di una 500. Il vendor protegge set() solo per
 * InvalidFormatException (→ null) e lascia senza rete sia gli altri
 * Throwable sia tutto il get(): i siti verificati che esercitano get() sono
 * fuori dal controllo app — il run-id degli hook afterStateUpdated
 * (HasState::callAfterStateUpdatedHooks: md5(json_encode(getState()))), le
 * letture $get/getState e le injection $state delle closure vicine
 * (Component::resolveClosureDependencies), getOldState e la dehydratation
 * al salvataggio; e su set() un array craftato lancia
 * TypeError/ErrorException (concat), non InvalidFormatException.
 *
 * La validazione e le regole cross-field (afterOrEqual) NON attraversano il
 * cast: girano su raw state e sono già exception-safe nel vendor
 * (mutateStateForValidation cattura Throwable; getDateTime — helper del
 * VALIDATORE Laravel, non di Filament — cattura Exception) — il gate al
 * salvataggio resta la regola date del picker e il degrado a null non la
 * sostituisce (prima valida, poi dehydra).
 *
 * Tradeoff dichiarato e consapevole (precedente vendor: mutateStateForValidation
 * fa lo stesso): il catch su Throwable maschera anche un config bug —
 * APP_TIMEZONE invalido lancia "Unknown or bad timezone" su ogni lettura e
 * qui degrada a null in silenzio invece di 500are rumorosamente.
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
