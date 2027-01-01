<?php

declare(strict_types=1);

use App\Support\TrustedHostConfig;
use App\Support\TrustedProxyConfig;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        // In production the app sits behind Traefik/Dokploy, so the real
        // client IP only arrives via X-Forwarded-* headers. Those headers are
        // honored exclusively when the direct peer belongs to one of the
        // configured proxy networks: an empty or unset TRUSTED_PROXIES trusts
        // nothing and keeps single-tenant dev/CI behavior unchanged. The
        // parsing and the catch-all guard live in TrustedProxyConfig::fromString().
        $middleware->trustProxies(
            at: TrustedProxyConfig::fromString((string) env('TRUSTED_PROXIES')),
            headers: Request::HEADER_X_FORWARDED_TRAEFIK,
        );

        // #197: gli asset serviti da asset() (favicon) non devono dipendere
        // dallo Host header della request. TRUSTED_HOSTS elenca gli host
        // ESATTI su cui l'app è servita (entry con wildcard rifiutate al
        // boot da TrustedHostConfig): un host fuori lista è rifiutato come
        // 400 client error. Vuoto = feature off, dev/CI invariati (stessa
        // semantica di TRUSTED_PROXIES vuoto). subdomains=false: solo gli
        // host dichiarati — il vendor default (app.url + sottodomini
        // impliciti) creerebbe una restrizione non richiesta quando
        // TRUSTED_HOSTS è vuoto.
        $middleware->trustHosts(
            at: TrustedHostConfig::fromString((string) env('TRUSTED_HOSTS')),
            subdomains: false,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // #197: un Host fuori dai pattern fidati lancia
        // SuspiciousOperationException (Symfony) che il framework NON mappa:
        // senza questa regola sarebbe un 500 con log-noise — esattamente la
        // classe di bug chiusa da #263. L'host è input dell'attacker: la
        // violazione è un errore client (400), non dell'app, e non va nel log.
        $exceptions->render(function (SuspiciousOperationException $e, Request $request) {
            return response('Untrusted Host.', 400);
        });
        $exceptions->dontReport(SuspiciousOperationException::class);
    })
    ->create();
