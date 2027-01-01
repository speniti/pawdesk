<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Normalizzazione fail-closed di un bound periodo che arriva da input
 * utente scrivibile. Quattro consumatori: le closure di query e indicatori
 * dei filtri periodo (#263 — il vendor passa lo state Livewire RAW alle
 * closure, HasFilters::getTableFilterState, nessuna validazione di mezzo),
 * il ricalcolo dell'end_time del form appuntamento e fetchEvents del
 * calendario (#325 — input JS/state forgiabile). Il DatePicker legittimo
 * scrive una stringa Y-m-d o ISO 8601, ma una request craftata può mettere
 * qualsiasi cosa — Carbon::parse su una stringa malformata lancia
 * InvalidFormatException, su un array lancia TypeError, entrambi 500
 * (vettori riprodotti: vedi i test).
 *
 * Il contratto è quello del ramo blank() esistente nei filtri: un bound non
 * interpretabile degrada a null e viene ignorato come un vuoto — la
 * superficie continua a funzionare con i bound legittimi, mai una 500. Le
 * due query dei filtri restano separate perché differiscono legittimamente
 * (whereHas('appointment') vs where diretto): qui vive solo il parse
 * condiviso, senza astrazione forzata delle superfici.
 *
 * Ambito della promessa (re-review security #263): il "mai 500" vale sul
 * percorso di consumo query/indicatori — con persistFiltersInSession un
 * bound NON-scalare craftato resta in sessione e 500a nei path vendor di
 * fill/reset della form (DateTimeStateCast), indipendente da qui: follow-up
 * dedicato. Il parse assume la dehydration di default del DatePicker
 * ('Y-m-d'): se una superficie introducesse un format() custom, il parse va
 * stretto a createFromFormat per evitare il bias americano di Carbon sulle
 * date ambigue (re-review code-reviewer #263).
 */
final class PeriodBound
{
    public static function parse(mixed $value): ?Carbon
    {
        // Solo stringhe: la guardia intercetta l'array forgiato (TypeError
        // vector) e gli scalari (senza di essa Carbon::parse('')/parse(null)
        // non lanciano ma tornano "oggi" — bound fantasma su input vuoto),
        // mai il catch.
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        // Throwable, non InvalidFormatException: il TypeError del vettore
        // array arriva qui solo se lo state muta in futuro — il parse è
        // fail-closed per costruzione.
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
