<?php

declare(strict_types=1);

use App\Support\TrustedHostConfig;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\get;

function defineHostRoute(): void
{
    Route::get('/_testing/host', fn () => response('host: '.request()->getHost()));
}

beforeEach(function () {
    // Lo state statico di Symfony Request è process-wide: i pattern fidati
    // settati da un test restaurebbero negli altri.
    Request::setTrustedHosts([]);
});

afterEach(function () {
    Request::setTrustedHosts([]);
});

test('the bootstrap wires TRUSTED_HOSTS into the middleware', function () {
    // Stesso protocollo di TrustedProxiesTest: il closure di withMiddleware
    // firea al primo build del kernel per container e Configuration\Middleware
    // chiama TrustHosts::at subito. Il wiring passa un CALLABLE (il closure
    // di bootstrap gira anche sull'afterResolving del console kernel, dove
    // config può non essere bound — la computazione è lazy a request time),
    // quindi il test lo INVOKA: il risultato deve combaciare con la stessa
    // computazione fatta all'assert (env()/config() auto-consistenti come
    // nel gemello proxy).
    $this->refreshApplication();

    $alwaysTrust = new ReflectionProperty(TrustHosts::class, 'alwaysTrust');
    $alwaysTrust->setAccessible(true);
    $subdomains = new ReflectionProperty(TrustHosts::class, 'subdomains');
    $subdomains->setAccessible(true);

    $patterns = ($alwaysTrust->getValue())();

    expect($patterns)
        ->toBe(TrustedHostConfig::forServedHosts(
            (string) env('TRUSTED_HOSTS'),
            (string) config('app.url'),
        ))
        // subdomains: false è load-bearing per "vuoto = feature off": col
        // vendor default true, hosts() restituirebbe il pattern di app.url
        // anche a lista vuota e la feature non sarebbe mai off (re-review
        // #197, laravel-specialist).
        ->and($subdomains->getValue())->toBeFalse();
});

test('a request with an untrusted host is rejected as a client error', function () {
    // Simulazione esatta di ciò che il middleware fa fuori da local/unit
    // tests (shouldSpecifyTrustedHosts li esclude): setTrustedHosts sui
    // pattern configurati. Il framework mappa già
    // SuspiciousOperationException (RequestExceptionInterface) → 400
    // BadRequestHttpException e non la logga (internalDontReport):
    // vendor-native, niente 500 né log-noise (#263 family). L'assert è
    // solo sullo status: il body di produzione è la pagina statica del
    // framework, la reflection dell'host esiste solo nelle pagine debug
    // (dev-only) — non va pinnata.
    Request::setTrustedHosts(TrustedHostConfig::fromString('pawdesk.staging.example'));
    defineHostRoute();

    get('https://evil.example/_testing/host')->assertStatus(400);
});

test('the anchored patterns reject superstrings and prefixes', function () {
    // L'anchoring ^host$ è la proprietà anti-poisoning vera: senza di lui
    // un pattern matcherebbe per sottostringa e i domini sopra passerebbero
    // (re-review #197, test-automator — non pinnato comportamentalmente).
    Request::setTrustedHosts(TrustedHostConfig::fromString('pawdesk.staging.example'));
    defineHostRoute();

    get('https://pawdesk.staging.example.evil.test/_testing/host')->assertStatus(400);
    get('https://evilpawdesk.staging.example/_testing/host')->assertStatus(400);
});

test('a request from a trusted host is served', function () {
    Request::setTrustedHosts(TrustedHostConfig::fromString('pawdesk.staging.example'));
    defineHostRoute();

    get('https://pawdesk.staging.example/_testing/host')
        ->assertOk()
        ->assertSee('pawdesk.staging.example');
});

test('no trusted host patterns leaves the host unrestricted', function () {
    // TRUSTED_HOSTS vuoto: feature off, il dev/CI esistente non cambia
    // (stessa semantica di TRUSTED_PROXIES vuoto — fail-closed è sul
    // PATH, non sulla rottura dell'ambiente esistente).
    Request::setTrustedHosts([]);
    defineHostRoute();

    get('https://evil.example/_testing/host')
        ->assertOk()
        ->assertSee('evil.example');
});

test('an untrusted host rejection is not reported to the logs', function () {
    // La violazione è input dell'attacker, non un errore dell'app. Il pin
    // è sul contratto end-state ("questa eccezione non va in log,
    // qualunque cosa lo garantisca" — re-review #197): oggi il framework
    // lo garantisce via internalDontReport (RequestExceptionInterface).
    expect($this->app->make(ExceptionHandler::class)
        ->shouldReport(new Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException()))->toBeFalse();
});
