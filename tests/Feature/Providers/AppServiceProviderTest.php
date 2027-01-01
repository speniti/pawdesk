<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

test('preventLazyLoading stays strict when the app runs in production', function () {
    // #216: la severità era invertita — prevent in dev/test, permissivo in
    // produzione (i lazy load passavano in silenzio esattamente dove un
    // N+1 pesa di più). L'igiene deve reggere ovunque: ri-boot del
    // provider con l'ambiente production simulato. Lo swap è su
    // $app['env'] e NON su config('app.env'): environment()/isProduction()
    // leggono il container — un futuro refactor verso config() vacuerebbe
    // il test in silenzio (re-review r3, code-reviewer).
    $this->app['env'] = 'production';

    (new AppServiceProvider($this->app))->boot();

    expect(Model::preventsLazyLoading())->toBeTrue();
});

test('asset urls use the pinned root url host, not the forged request host', function () {
    // #197: asset() senza root pinato segue lo Host header della request —
    // con cache/proxy a monte un Host imprevisto riscrive il dominio degli
    // href (asset poisoning cosmetico). Il pin production-simulated: l'host
    // viene da config('app.url'), mai dalla request. L'assert è
    // scheme-agnostic (sull'HOST): forceHttps(true) riscrive lo scheme del
    // forcedRoot in production-sim — con APP_URL=http://localhost (CI ships
    // .env.example) l'asset generato è https://localhost e un confronto
    // sulla stringa di config fallirebbe (re-review #197). L'UrlGenerator
    // registra un rebinding callback su 'request': l'instance swap basta a
    // far vedere al generator la request forgiata.
    $this->app['env'] = 'production';

    (new AppServiceProvider($this->app))->boot();

    $this->app->instance('request', Request::create('https://evil.example/login'));

    expect(asset('favicon.svg'))
        ->toStartWith('https://'.parse_url(config('app.url'), PHP_URL_HOST))
        ->not->toContain('evil.example');
});

test('asset urls keep following the request host in testing', function () {
    // Il pin è ovunque tranne testing (ruling #197, stesso scope della
    // forceHttps gemella): il counter-test pina l'esclusione — senza il
    // guard env-specific un futuro refactor vacuerebbe la distinzione in
    // silenzio.
    $this->app->instance('request', Request::create('https://evil.example/login'));

    expect(asset('favicon.svg'))->toContain('evil.example');
});

test('generated urls inherit the pinned root for customer-facing links', function () {
    // #197: i link verso i CLIENTI (magic link via route(), reset password,
    // email verification — superfici future) vengono assemblati dallo
    // UrlGenerator: col pin il root è deterministico su APP_URL invece di
    // seguire l'host della request (poisoning del link di login).
    // Re-review #197, code-reviewer M5. Il pin usa URL::to e non una route
    // named: il nameList è costruito all'add, prima che ->name() scatti
    // sulla fluent chain — le route named runtime non risolvono nel
    // contesto test (comportamento vendor pre-esistente).
    $this->app['env'] = 'production';

    (new AppServiceProvider($this->app))->boot();

    $this->app->instance('request', Request::create('https://evil.example/login'));

    expect(URL::to('/auth/magic-link/token'))
        ->toStartWith('https://'.parse_url(config('app.url'), PHP_URL_HOST))
        ->not->toContain('evil.example');
});
