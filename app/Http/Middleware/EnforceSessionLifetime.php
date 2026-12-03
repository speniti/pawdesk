<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impone un tetto assoluto di durata della sessione dal login (#158).
 *
 * `SESSION_LIFETIME` di Laravel è una sliding window (inattività): con
 * attività periodica la sessione non scadrebbe mai. Qui la finestra di 72h è
 * riservata alle sessioni autenticate con MFA attiva (`auth_mfa_verified` +
 * hash del secret MFA verificato ancora coincidente con quello dell'utente),
 * mentre senza MFA il tetto è 12h. Se `auth_started_at` manca, è non intero,
 * non positivo o oltre la tolleranza di clock skew, il middleware è fail-closed.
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

    public const string STARTED_AT_KEY = 'auth_started_at';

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
        $currentSecret = $user instanceof HasAppAuthentication
            ? $user->getAppAuthenticationSecret()
            : null;
        $verifiedSecretHash = $request->session()->get(self::MFA_SECRET_HASH_KEY);

        $mfaPrivileged = $request->session()->get(self::MFA_VERIFIED_KEY) === true
            && is_string($currentSecret)
            && $currentSecret !== ''
            && is_string($verifiedSecretHash)
            && hash_equals($verifiedSecretHash, hash('sha256', $currentSecret));

        $now = now()->timestamp;
        $startedAt = $request->session()->get(self::STARTED_AT_KEY);

        if (! is_int($startedAt) || $startedAt <= 0 || $startedAt > ($now + self::MAX_CLOCK_SKEW_SECONDS)) {
            return $this->expireSession($request);
        }

        $maxLifetimeSeconds = $mfaPrivileged
            ? self::MAX_LIFETIME_WITH_MFA_SECONDS
            : self::MAX_LIFETIME_WITHOUT_MFA_SECONDS;

        if (($now - $startedAt) >= $maxLifetimeSeconds) {
            return $this->expireSession($request);
        }

        return $next($request);
    }

    private function expireSession(Request $request): Response
    {
        Filament::auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->to(Filament::getLoginUrl() ?? '/')
            ->with('danger', "La tua sessione è scaduta. Effettua nuovamente l'accesso.");
    }
}
