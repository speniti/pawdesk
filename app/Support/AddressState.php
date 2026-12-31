<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Arr;
use Peniti\FilamentMapbox\Geocoder\AddressInfo;
use Throwable;

/**
 * Normalizzazione dello state del campo Geocoder (#279). Il campo del
 * plugin estende Field direttamente e non gode della textualState()
 * implicita che il vendor applica a TextInput e Textarea; il suo state
 * legittimo è DOPPIO: stringa (da DB, o state non-structured) o ARRAY
 * structured a nove chiavi (il JS scrive l'oggetto indirizzo alla
 * selezione — anche su un record con address NULL).
 *
 * La singola fonte di verità qui serve a quattro consumatori: i mutatori
 * di CreateCustomer, FirstVisitWizard, EditCustomer e l'inline creation
 * di AppointmentForm — senza il quarto il fix2 lasciava un 500 su un
 * flusso utente legittimo (re-review r2, laravel-specialist).
 */
final class AddressState
{
    /** Le nove chiavi che AddressInfoSynth::hydrate e il JS vendor scrivono. */
    private const ALLOWLIST = [
        'placeName', 'address', 'houseNumber', 'street',
        'postcode', 'place', 'region', 'country', 'coords',
    ];

    /**
     * Lo state è stringificabile senza sorprese: una stringa qualunque
     * (colonna varchar, rendering escaped nel panel) oppure un array
     * non vuoto che AddressInfo accetta al costruttore — le shape
     * malformate (membri non-scalar sotto chiavi allowlistate) sono
     * respinte QUI, così il TypeError non raggiunge mai i mutatori.
     */
    public static function isNormalizable(mixed $state): bool
    {
        if (is_string($state)) {
            return true;
        }

        if (! is_array($state) || $state === []) {
            return false;
        }

        try {
            self::build($state);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Il valore per la colonna nelle superfici dove la stringa è uno state
     * legittimo (edit e inline booking: la stringa da DB o digitata a
     * mano). L'array structured viene stringificato via AddressInfo, ogni
     * altro state (empty array, shape malformata, non-array non-string)
     * degrada a null — un 500 o un junk-write json-encoded non sono mai
     * un esito. Le superfici di CREAZIONE (CreateCustomer, wizard) usano
     * stringifyStructured: lì una stringa nello state è forged.
     */
    public static function stringify(mixed $state): ?string
    {
        if (is_string($state)) {
            return $state;
        }

        return self::stringifyStructured($state);
    }

    /**
     * La variante fail-closed del wizard (pin FirstVisitWizardActionTest):
     * SOLO l'array structured generato dal geocoder viene stringificato —
     * una stringa nello state non è mai un input atteso lì e resta un skip,
     * come prima della #279.
     */
    public static function stringifyStructured(mixed $state): ?string
    {
        if (! is_array($state) || $state === []) {
            return null;
        }

        try {
            return self::build($state);
        } catch (Throwable) {
            return null;
        }
    }

    private static function build(array $state): string
    {
        return (string) new AddressInfo(...Arr::only($state, self::ALLOWLIST));
    }
}
