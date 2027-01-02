<?php

declare(strict_types=1);

use App\Support\TrustedHostConfig;
use App\Support\TrustedProxyConfig;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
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
        // ESATTI extra su cui l'app è servita (entry implausibili rifiutate
        // al boot da TrustedHostConfig): l'host di APP_URL è auto-appeso
        // quando la variabile è impostata (forServedHosts), così il dominio
        // canonico non può essere escluso per errore. Un host fuori lista è
        // rifiutato come 400 client error — il framework mappa già
        // SuspiciousOperationException (RequestExceptionInterface) →
        // BadRequestHttpException e non la logga (internalDontReport):
        // vendor-native, niente 500 né log-noise. Vuoto = feature off,
        // dev/CI invariati (stessa semantica di TRUSTED_PROXIES vuoto).
        // subdomains=false: solo gli host dichiarati — il vendor default
        // (app.url + sottodomini impliciti) creerebbe una restrizione non
        // richiesta quando TRUSTED_HOSTS è vuoto. Il pattern è un CALLABLE,
        // non un array: il closure gira dopo il withConsole afterResolving
        // in un contesto dove config può non essere bound (stesso motivo per
        // cui trustProxies usa env()) — la computazione lazy a request
        // time trova config e env entrambi disponibili.
        $middleware->trustHosts(
            at: fn (): array => TrustedHostConfig::forServedHosts(
                (string) env('TRUSTED_HOSTS'),
                (string) config('app.url'),
            ),
            subdomains: false,
        );
    })
    // Il singleton dell'ExceptionHandler si registra QUI (ApplicationBuilder::withExceptions):
    // rimuovere del tutto la chiamata — come fecero le prime revisioni di
    // questo fix — elimina il binding e ogni eccezione diventa
    // BindingResolutionException.
    ->withExceptions()
    ->create();
