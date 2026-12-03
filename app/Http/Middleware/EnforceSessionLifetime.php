<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SessionHardExpire;
use Closure;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impone un tetto assoluto di durata della sessione dal login (#158) e, dal
 * #174, gestisce la quarantena di rinnovo per le sessioni MFA-privilegiate.
 *
 * `SESSION_LIFETIME` di Laravel è una sliding window (inattività): con
 * attività periodica la sessione non scadrebbe mai. Qui la finestra di 72h è
 * riservata alle sessioni autenticate con MFA attiva (`auth_mfa_verified` +
 * hash del secret MFA verificato ancora coincidente con quello dell'utente),
 * mentre senza MFA il tetto è 12h. Se `auth_started_at` manca, è non intero,
 * non positivo o oltre la tolleranza di clock skew, il middleware è fail-closed.
 *
 * Al cap di 72h una sessione MFA-privilegiata NON muore: entra in quarantena
 * (`auth_quarantined_at`, stamp fisso, TTL 60min) e ogni route autenticata
 * instrada alla step-up TOTP (SessionStepUp) che rinfresca il window. Senza
 * MFA il cap resta un logout duro.
 *
 * Implementa AuthenticatesSessions: il marker entra nella priority map del
 * Kernel subito dopo Authenticate/ThrottleRequests e PRIMA di
 * SubstituteBindings e DispatchServingFilamentEvent — la scadenza deve
 * vincere sulla risoluzione di route-model binding e sull'evento
 * ServingFilament (review laravel-specialist 02/12/2026, #158).
 */
class EnforceSessionLifetime implements AuthenticatesSessions
{
    public const int MAX_CLOCK_SKEW_SECONDS = 60;

    public const int MAX_LIFETIME_WITH_MFA_SECONDS = 72 * 3600;

    public const int MAX_LIFETIME_WITHOUT_MFA_SECONDS = 12 * 3600;

    public const string MFA_SECRET_HASH_KEY = 'auth_mfa_secret_hash';

    public const string MFA_VERIFIED_KEY = 'auth_mfa_verified';

    public const int QUARANTINE_TTL_SECONDS = 3600;

    /**
     * Ingresso in quarantena al cap assoluto per le sessioni MFA-privilegiate
     * (#174): stamp FISSO, la vita della quarantena è governata dal TTL
     * esplicito e mai dall'uso della sessione.
     */
    public const string QUARANTINED_AT_KEY = 'auth_quarantined_at';

    public const string STARTED_AT_KEY = 'auth_started_at';

    /**
     * Route della pagina di rinnovo via step-up TOTP (#174). Il nome COMPLETO
     * include i prefissi di Filament (filament.<panel-id>.) e serve sia a
     * route() per il redirect sia a routeIs nell'esenzione difensiva sotto.
     *
     * NOTA (review laravel-specialist 03/12/2026, m1): la route step-up è una
     * custom route SENZA authMiddleware — non porta il persistent middleware,
     * quindi gli update Livewire della pagina NON passano mai da qui e il
     * ramo routeIs è irrangiungibile oggi (puro defense-in-depth). La
     * protezione reale della pagina è la self-guardia di mount+submit in
     * SessionStepUp.
     */
    public const string STEP_UP_ROUTE_NAME = 'filament.pawdesk.auth.session-step-up';

    /**
     * La definizione UNICA di "sessione MFA-privilegiata": flag verificato +
     * hash in sessione coincidente col secret corrente dell'utente. Il gate
     * del middleware e la pagina di step-up devono concordare SEMPRE su cosa
     * abbia il privilegio 72h — un drift tra le due copie renderebbe la
     * pagina più permissiva del gate (review laravel-specialist 03/12/2026,
     * m2; sostituisce la copia locale di SessionStepUp).
     */
    public static function isMfaPrivileged(mixed $user, Session $session): bool
    {
        $currentSecret = $user instanceof HasAppAuthentication
            ? $user->getAppAuthenticationSecret()
            : null;

        $verifiedSecretHash = $session->get(self::MFA_SECRET_HASH_KEY);

        return $session->get(self::MFA_VERIFIED_KEY) === true
            && is_string($currentSecret)
            && $currentSecret !== ''
            && is_string($verifiedSecretHash)
            && hash_equals($verifiedSecretHash, hash('sha256', $currentSecret));
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Logout volontario su sessione scaduta: lasciare il controllo a
        // LogoutController evita il banner "sessione scaduta" su un'azione
        // intenzionale, senza alcun costo di sicurezza (il logout invalida e
        // rigenera comunque) (review laravel-specialist 02/12/2026, #158).
        if ($request->routeIs('filament.*.auth.logout')) {
            return $next($request);
        }

        // Il contratto del guard è ?Authenticatable: la risoluzione concreta
        // passa da una variabile mixed, così la guardia d'interfaccia sotto
        // resta significativa anche se Filament aggiungesse tipi più precisi.
        /** @var mixed $user */
        $user = Filament::auth()->user();

        if ($user === null) {
            return $next($request);
        }

        // Modello senza il contract MFA (impossibile oggi con l'unico guard
        // App\Models\User, idioma Filament di DisableAppAuthenticationAction):
        // niente privilegio 72h, solo il tetto 12h.
        $mfaPrivileged = self::isMfaPrivileged($user, $request->session());

        $now = now()->timestamp;
        $startedAt = $request->session()->get(self::STARTED_AT_KEY);

        if (! is_int($startedAt) || $startedAt <= 0 || $startedAt > ($now + self::MAX_CLOCK_SKEW_SECONDS)) {
            return $this->expireSession($request);
        }

        $quarantinedAt = $request->session()->get(self::QUARANTINED_AT_KEY);

        if ($quarantinedAt !== null) {
            // Lo stamp e l'istante vengono passati UNA volta sola: rileggerli
            // nelle sotto-routine potrebbe a cavallo di secondo dare valori
            // divergenti (review laravel-specialist 03/12/2026, I2).
            return $this->quarantineResponse($request, $next, $mfaPrivileged, $quarantinedAt, $now);
        }

        $maxLifetimeSeconds = $mfaPrivileged
            ? self::MAX_LIFETIME_WITH_MFA_SECONDS
            : self::MAX_LIFETIME_WITHOUT_MFA_SECONDS;

        if (($now - $startedAt) >= $maxLifetimeSeconds) {
            if ($mfaPrivileged) {
                // Rinnovo via step-up TOTP (#174): il codice prova possesso
                // del secondo fattore senza passare dall'email, quindi la
                // sessione non muore — entra in quarantena. Stamp FISSO: la
                // vita della quarantena non si rinnova con l'uso.
                $request->session()->put(self::QUARANTINED_AT_KEY, $now);

                // url.intended solo su richieste non-Livewire (review
                // test-automator 03/12/2026, I2): su un update persistent
                // fullUrl() ricostruisce la pagina dal memo path — la
                // scrittura sarebbe un duplicato della navigazione piena e
                // url.intended riflette sempre una navigazione vera.
                if (! $request->hasHeader('X-Livewire')) {
                    $request->session()->put('url.intended', $request->fullUrl());
                }

                return redirect()->to((string) route(self::STEP_UP_ROUTE_NAME));
            }

            return $this->expireSession($request);
        }

        return $next($request);
    }

    private function expireSession(Request $request): Response
    {
        // Semantica condivisa con la pagina di step-up (#174): logout +
        // invalidate + regenerateToken — con driver database la riga della
        // sessione viene cancellata.
        SessionHardExpire::terminate();

        return redirect()
            ->to(Filament::getLoginUrl() ?? '/')
            ->with('danger', "La tua sessione è scaduta. Effettua nuovamente l'accesso.");
    }

    /**
     * Risposta per una sessione già in quarantena: ogni route autenticata
     * instrada alla step-up (il gate copre tutto, la quarantena non è
     * bucabile) e lo stamp d'ingresso NON viene mai riscritto — la vita
     * della quarantena è governata dal TTL fisso, non dall'uso (#174).
     *
     * @param  Closure(Request): Response  $next
     */
    private function quarantineResponse(Request $request, Closure $next, bool $mfaPrivileged, mixed $quarantinedAt, int $now): Response
    {
        if (! is_int($quarantinedAt) || $quarantinedAt <= 0 || $quarantinedAt > ($now + self::MAX_CLOCK_SKEW_SECONDS)) {
            return $this->expireSession($request);
        }

        if (($now - $quarantinedAt) >= self::QUARANTINE_TTL_SECONDS) {
            // Il TTL rende la quarantena un cul-de-sac NON perpetuo: senza
            // questa uscita, ogni richiesta alla step-up rinfrescherebbe
            // last_activity e il GC di Laravel non toccherebbe mai la riga.
            return $this->expireSession($request);
        }

        if (! $mfaPrivileged) {
            // Privilegio perso durante la quarantena (ri-registro dell'
            // authenticator con nuovo secret o disattivazione MFA da altra
            // sessione): la quarantena non è rinnovabile col nuovo secret e
            // il fattore che la giustificava non esiste più — hard-expire
            // immediato, anche sulla route step-up (#174).
            return $this->expireSession($request);
        }

        if ($request->routeIs(self::STEP_UP_ROUTE_NAME)) {
            return $next($request);
        }

        return redirect()->to((string) route(self::STEP_UP_ROUTE_NAME));
    }
}
