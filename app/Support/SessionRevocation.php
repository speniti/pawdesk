<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Revoca delle sessioni in tabella per SQL diretto (#159).
 *
 * In produzione SESSION_DRIVER=database, quindi una riga cancellata qui è una
 * sessione morta alla request successiva (cookie senza riga → utente guest).
 * Nei test (array driver) la tabella esiste comunque e viene popolata a mano:
 * la semantica SQL è identica.
 */
final class SessionRevocation
{
    /**
     * Elimina TUTTE le sessioni dell'utente: per chi ha perso il fattore
     * forte (reset MFA) o ha cambiato identità (cambio email confermato)
     * nessuna sessione attiva è più fidata.
     */
    public static function revokeAllFor(Authenticatable $user): void
    {
        DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier())
            ->delete();
    }

    /**
     * Elimina le sessioni dell'utente TRANNE quella indicata: per un attore
     * che ha appena dimostrato il possesso del fattore (step-up TOTP riuscito)
     * la sessione corrente è fidata, le altre no.
     */
    public static function revokeOthersFor(Authenticatable $user, ?string $keepSessionId = null): void
    {
        $keepSessionId ??= session()->getId();

        $query = DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier());

        // Un id vuoto non esclude nulla: tutte le righe dell'utente muoiono.
        if ($keepSessionId !== '') {
            $query->where('id', '!=', $keepSessionId);
        }

        $query->delete();
    }
}
