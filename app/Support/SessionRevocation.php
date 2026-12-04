<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Revoca delle sessioni in tabella per SQL diretto (#159).
 *
 * In produzione SESSION_DRIVER=database, quindi una riga cancellata qui è una
 * sessione morta alla request successiva (cookie senza riga → utente guest).
 * Nei test (array driver) la tabella esiste comunque e viene popolata a mano:
 * la semantica SQL è identica. app:check-production-config fallisce se il
 * driver di produzione non è database — senza righe su tabella questa revoca
 * sarebbe un no-op silenzioso (review security-engineer 03/12/2026, #159 m1).
 */
final class SessionRevocation
{
    /**
     * Le sessioni attive dell'utente per l'elenco self-service (#161): più
     * recenti per prime, senza payload.
     *
     * @return array<int, object{id: string, user_agent: string|null, last_activity: int}>
     */
    public static function activeSessionsFor(Authenticatable $user): array
    {
        return self::table()
            ->where('user_id', $user->getAuthIdentifier())
            ->orderByDesc('last_activity')
            ->get(['id', 'user_agent', 'last_activity'])
            ->all();
    }

    /**
     * Elimina TUTTE le sessioni dell'utente: per chi ha perso il fattore
     * forte (reset MFA) o ha cambiato identità (cambio email confermato)
     * nessuna sessione attiva è più fidata.
     */
    public static function revokeAllFor(Authenticatable $user): void
    {
        self::table()
            ->where('user_id', $user->getAuthIdentifier())
            ->delete();
    }

    /**
     * Revoca SINGOLA dal kill-switch self-service (#161): accetta il
     * SURROGATO (surrogateFor) e risolve l'id reale matchando le sessioni
     * dell'utente — un wire:call contraffatto con l'id (o il surrogato) di
     * un'altra utenza non risolve nulla. La sessione corrente è rifiutata
     * esplicitamente in revokeOneFor: la UI non la offre e il logout esiste
     * già altrove.
     *
     * @return int righe eliminate (0 = surrogato ignoto, id altrui o corrente).
     */
    public static function revokeOneByHashFor(Authenticatable $user, string $sessionHash): int
    {
        foreach (self::activeSessionsFor($user) as $session) {
            if (hash_equals(self::surrogateFor((string) $session->id), $sessionHash)) {
                return self::revokeOneFor($user, (string) $session->id);
            }
        }

        return 0;
    }

    /**
     * Elimina le sessioni dell'utente TRANNE quella indicata: per un attore
     * che ha appena dimostrato il possesso del fattore (step-up TOTP riuscito)
     * la sessione corrente è fidata, le altre no.
     */
    public static function revokeOthersFor(Authenticatable $user, ?string $keepSessionId = null): void
    {
        $keepSessionId ??= session()->getId();

        $query = self::table()
            ->where('user_id', $user->getAuthIdentifier());

        // Un id vuoto non esclude nulla: tutte le righe dell'utente muoiono.
        if ($keepSessionId !== '') {
            $query->where('id', '!=', $keepSessionId);
        }

        $query->delete();
    }

    /**
     * Il surrogato NON reversibile dell'id di sessione per il markup del
     * Profilo (#161, review security s2): col driver database l'id È il
     * valore del cookie di sessione — scriverlo in wire:key o negli
     * argomenti action permetterebbe a JS same-origin di leggere gli id
     * delle sessioni sorelle bypassando HttpOnly.
     */
    public static function surrogateFor(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    private static function revokeOneFor(Authenticatable $user, string $sessionId): int
    {
        if ($sessionId === session()->getId()) {
            return 0;
        }

        return self::table()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('id', $sessionId)
            ->delete();
    }

    /**
     * La connessione segue `config('session.connection')`: con un secondo
     * database dedicato alle sessioni, l'SQL deve colpire la tabella dove le
     * sessioni vivono davvero, non la connessione di default.
     */
    private static function table(): Builder
    {
        $connection = config('session.connection');

        return DB::connection(is_string($connection) && $connection !== '' ? $connection : null)
            ->table((string) config('session.table', 'sessions'));
    }
}
