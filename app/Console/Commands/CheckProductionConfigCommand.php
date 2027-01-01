<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\TrustedHostConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:check-production-config')]
#[Description('Fail if unsafe configuration is enabled in production')]
class CheckProductionConfigCommand extends Command
{
    public function handle(): int
    {
        // After bootstrap, isProduction() is config-derived (LoadConfiguration
        // rebinds env from config, cached config included), so these checks use
        // the exact same inputs the framework uses at runtime. In this stack
        // that is sound: bootstrap/cache is not persisted and AUTORUN's
        // optimize rebuilds the cache from the compose-forced env at every
        // container start (#73, #157).
        if (! $this->laravel->isProduction()) {
            return self::SUCCESS;
        }

        $failed = false;

        if (config('app.debug')) {
            $this->error('APP_DEBUG is enabled in production: verbose stack traces would leak secrets. Set APP_DEBUG=0 and redeploy.');
            $failed = true;
        }

        if (config('session.secure') !== true) {
            $this->error('SESSION_SECURE_COOKIE is not enabled in production: session cookies could be issued without the Secure flag. Set SESSION_SECURE_COOKIE=true and redeploy.');
            $failed = true;
        }

        if (config('session.encrypt') !== true) {
            $this->warn('SESSION_ENCRYPT is not enabled in production: session payloads are stored in plaintext at rest (including database backups). Set SESSION_ENCRYPT=true to enable encryption.');
        }

        $sessionLifetime = config('session.lifetime');

        if (! is_int($sessionLifetime) || $sessionLifetime <= 0 || $sessionLifetime > 1440) {
            $this->error('SESSION_LIFETIME is out of bounds in production (expected 1..1440 minutes). Set SESSION_LIFETIME=1440 and redeploy.');
            $failed = true;
        }

        // La revoca di sessioni (#159) — cambio email confermato, disattivazione
        // MFA, reset — opera con SQL diretto sulla tabella sessions: con un
        // driver diverso cancellerebbe righe senza revocare nulla.
        if (config('session.driver') !== 'database') {
            $this->error('SESSION_DRIVER must be database in production: session revocation (email change, MFA disable/reset) works via SQL on the sessions table. Set SESSION_DRIVER=database and redeploy.');
            $failed = true;
        }

        // #197: con TRUSTED_HOSTS attivo, il healthcheck del compose invia
        // Host: localhost — senza di lui in lista, /up risponde 400 e il
        // container risulta unhealthy: worker e scheduler (depends_on
        // service_healthy) non partono mai, con la UI apparentemente viva.
        // L'host di APP_URL è auto-appeso da forServedHosts. Gli input sono
        // gli stessi del wiring al boot (env di processo, vedi il commento
        // iniziale sul config:cache).
        $trustedHosts = TrustedHostConfig::forServedHosts(
            (string) env('TRUSTED_HOSTS'),
            (string) config('app.url'),
        );

        if ($trustedHosts !== [] && ! in_array('^localhost$', $trustedHosts, true)) {
            $this->error('TRUSTED_HOSTS is enabled without localhost: the compose healthcheck requests /up with Host: localhost and would receive a 400, leaving the container unhealthy — worker and scheduler (depends_on service_healthy) would never start. Add localhost to TRUSTED_HOSTS and redeploy.');
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
