<?php

declare(strict_types=1);

use App\Support\TrustedHostConfig;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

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
    // chiama TrustHosts::at subito (i statici sono settati a boot). Asserting
    // contro env() all'assert keeps the expectation self-consistent whatever
    // the local .env contains (CI ships an empty TRUSTED_HOSTS and expects []).
    $this->refreshApplication();

    $alwaysTrust = new ReflectionProperty(TrustHosts::class, 'alwaysTrust');
    $alwaysTrust->setAccessible(true);

    expect($alwaysTrust->getValue())
        ->toBe(TrustedHostConfig::fromString((string) env('TRUSTED_HOSTS')));
});

test('a request with an untrusted host is rejected as a client error', function () {
    // Simulazione esatta di ciò che il middleware fa fuori da local/unit
    // tests (shouldSpecifyTrustedHosts li esclude): setTrustedHosts sui
    // pattern configurati. L'host estraneo deve essere RIFIUTATO come errore
    // client (400), non 500 con log-noise (#263): l'host è input
    // dell'attacker, la violazione è sua, non dell'app.
    Request::setTrustedHosts(TrustedHostConfig::fromString('pawdesk.staging.example'));
    defineHostRoute();

    get('https://evil.example/_testing/host')
        ->assertStatus(400)
        ->assertSee('Untrusted Host');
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
    // La violazione è input dell'attacker, non un errore dell'app: il
    // mapping bootstrap la marca dontReport (niente log-noise DoS-able) e
    // la renderizza 400. shouldReport è l'API pubblica che riflette
    // l'ignoring configurato nel closure withExceptions.
    expect($this->app->make(ExceptionHandler::class)
        ->shouldReport(new SuspiciousOperationException()))->toBeFalse();
});
