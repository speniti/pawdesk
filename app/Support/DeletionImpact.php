<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Customer;
use App\Models\Pet;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * L'avviso informativo della delete di clienti e pet (#306, ruling: niente
 * blocco — il diritto all'oblio GDPR rende la cancellazione di un cliente un
 * diritto, a differenza dei Services che hanno l'archiviazione come via
 * d'uscita e la guard bloccante #244). Le FK del dominio sono tutte
 * cascadeOnDelete: l'operatore deve vedere COSA distrugge prima di
 * confermare. Nessun messaggio quando non c'è storico collegato → la conferma
 * resta quella default del vendor, come nel #244.
 */
class DeletionImpact
{
    /**
     * @param  EloquentCollection<int, Customer>|Collection<int, Customer>|LazyCollection<int, Customer>  $customers
     */
    public static function customerBulkMessage(EloquentCollection|Collection|LazyCollection $customers): ?string
    {
        $carrying = $customers->filter(static fn (Customer $customer): bool => self::customerHasImpact($customer));

        if ($carrying->isEmpty()) {
            return null;
        }

        return trans_choice(
            ':count cliente selezionato ha animali o storico collegato: verrà eliminato insieme a tutto lo storico.|:count clienti selezionati hanno animali o storico collegati: verranno eliminati insieme a tutto lo storico.',
            $carrying->count(),
        );
    }

    public static function customerMessage(Customer $customer): ?string
    {
        // array_values dopo il filtro: array_filter preserva le chiavi e
        // phrase() indicizza da 0 — senza reindex un primo count a zero
        // produrrebbe un access su chiave inesistente.
        $parts = array_values(array_filter([
            self::unit($customer->pets()->count(), 'animale', 'animali'),
            self::unit($customer->appointments()->count(), 'appuntamento', 'appuntamenti'),
            self::unit($customer->treatments()->count(), 'trattamento', 'trattamenti'),
        ]));

        if ($parts === []) {
            return null;
        }

        return sprintf(
            'Eliminando «%s» verranno rimossi anche: %s. L\'operazione è irreversibile.',
            $customer->fullName,
            self::phrase($parts),
        );
    }

    /**
     * @param  EloquentCollection<int, Pet>|Collection<int, Pet>|LazyCollection<int, Pet>  $pets
     */
    public static function petBulkMessage(EloquentCollection|Collection|LazyCollection $pets): ?string
    {
        $carrying = $pets->filter(static fn (Pet $pet): bool => self::petHasImpact($pet));

        if ($carrying->isEmpty()) {
            return null;
        }

        return trans_choice(
            ':count animale selezionato ha appuntamenti o trattamenti nel suo storico: verrà eliminato insieme a tutto lo storico.|:count animali selezionati hanno appuntamenti o trattamenti nel loro storico: verranno eliminati insieme a tutto lo storico.',
            $carrying->count(),
        );
    }

    public static function petMessage(Pet $pet): ?string
    {
        $parts = array_values(array_filter([
            self::unit($pet->appointments()->count(), 'appuntamento', 'appuntamenti'),
            self::unit($pet->treatments()->count(), 'trattamento', 'trattamenti'),
        ]));

        if ($parts === []) {
            return null;
        }

        return sprintf(
            'Eliminando «%s» verranno rimossi anche: %s. L\'operazione è irreversibile.',
            $pet->name,
            self::phrase($parts),
        );
    }

    private static function customerHasImpact(Customer $customer): bool
    {
        return $customer->pets()->exists()
            || $customer->appointments()->exists()
            || $customer->treatments()->exists();
    }

    private static function petHasImpact(Pet $pet): bool
    {
        return $pet->appointments()->exists()
            || $pet->treatments()->exists();
    }

    /**
     * @param  list<string>  $parts
     * @return string Elenco tipo «2 animali, 5 appuntamenti e 7 trattamenti».
     */
    private static function phrase(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' e '.$last;
    }

    private static function unit(int $count, string $singular, string $plural): ?string
    {
        // null per il conteggio a zero: la voce scompare dal messaggio senza
        // che il filtro debba conoscere il formato della stringa formattata.
        if ($count === 0) {
            return null;
        }

        return $count.' '.($count === 1 ? $singular : $plural);
    }
}
