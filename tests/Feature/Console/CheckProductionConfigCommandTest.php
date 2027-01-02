<?php

declare(strict_types=1);

afterEach(function () {
    // I test TRUSTED_HOSTS scrivono $_ENV E $_SERVER (il reader Dotenv
    // interroga $_SERVER PRIMA di $_ENV — un solo store sarebbe ombreggiato
    // dal boot quando il .env contiene TRUSTED_HOSTS=): il cleanup qui
    // copre anche i percorsi che falliscono prima dell'unset in-body
    // (re-review #197, test-automator e CI).
    unset($_ENV['TRUSTED_HOSTS'], $_SERVER['TRUSTED_HOSTS']);
});

test('fails when debug mode is enabled in production', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_LIFETIME')
        ->doesntExpectOutputToContain('SESSION_DRIVER');
});

test('fails when session secure cookie is not strictly true in production', function (mixed $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => $value,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_LIFETIME')
        ->doesntExpectOutputToContain('SESSION_DRIVER');
})->with([
    'unset (null)' => [null],
    'disabled (false)' => [false],
    'string "0"' => ['0'],
    'string "1"' => ['1'],
    'empty string' => [''],
    'string "true"' => ['true'],
]);

test('warns without failing when session encryption is not strictly true in production', function (mixed $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => $value,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_LIFETIME')
        ->doesntExpectOutputToContain('SESSION_DRIVER');
})->with([
    'unset (null)' => [null],
    'disabled (false)' => [false],
    'string "0"' => ['0'],
    'string "1"' => ['1'],
    'empty string' => [''],
    'string "true"' => ['true'],
]);

test('passes when session lifetime is at the valid boundaries in production', function (int $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => $value,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
})->with([
    'lower bound (1)' => [1],
    'upper bound (1440)' => [1440],
]);

test('fails when session lifetime is out of bounds in production', function (mixed $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => $value,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_LIFETIME')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_DRIVER');
})->with([
    'unset (null)' => [null],
    'zero' => [0],
    'negative' => [-10],
    'string "1440"' => ['1440'],
    'above 24h cap (1441)' => [1441],
    '30 days (43200)' => [43200],
]);

test('fails when the session driver cannot revoke sessions in production', function (mixed $value) {
    // La revoca di sessioni (#159) — cambio email confermato, disattivazione
    // MFA, reset — opera con SQL diretto sulla tabella sessions: con un
    // driver diverso cancellerebbe righe senza revocare nulla.
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => $value,
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_DRIVER')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_LIFETIME');
})->with([
    'array (default test)' => ['array'],
    'file' => ['file'],
    'redis' => ['redis'],
    'cookie' => ['cookie'],
    'empty string' => [''],
    'unset (null)' => [null],
]);

test('reports all production configuration problems in a single run', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => false,
        'session.encrypt' => false,
        'session.driver' => 'redis',
        'session.lifetime' => 43200,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->expectsOutputToContain('SESSION_LIFETIME')
        ->expectsOutputToContain('SESSION_DRIVER');
});

test('passes cleanly when production config is hardened', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
});

test('fails when trusted hosts are enabled without localhost for the healthcheck', function () {
    // #197 (re-review, security-engineer): il healthcheck del compose invia
    // Host: localhost — senza di lui in lista, /up risponde 400 e il
    // container risulta unhealthy: worker e scheduler (depends_on
    // service_healthy) non partono mai, con la UI apparentemente viva. Gli
    // input del comando sono gli stessi del wiring al boot (env di
    // processo, vedi il commento sul config:cache).
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
        'app.url' => 'https://pawdesk.example',
    ]);
    $_ENV['TRUSTED_HOSTS'] = 'pawdesk.example';
    // Entrambi gli store: il reader Dotenv interroga $_SERVER prima di
    // $_ENV — in CI il boot scrive '' in $_SERVER dal .env copiato e lo
    // shadowing rendeva il guard cieco (fallimento CI 2027-01-02).
    $_SERVER['TRUSTED_HOSTS'] = 'pawdesk.example';

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('localhost');
});

test('passes when localhost is included in trusted hosts for the healthcheck', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.driver' => 'database',
        'session.lifetime' => 1440,
        'app.url' => 'https://pawdesk.example',
    ]);
    $_ENV['TRUSTED_HOSTS'] = 'pawdesk.example,localhost';
    // Entrambi gli store: il reader Dotenv interroga $_SERVER prima di $_ENV.
    $_SERVER['TRUSTED_HOSTS'] = 'pawdesk.example,localhost';

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutputToContain('localhost');
});

test('skips production checks outside production', function () {
    $this->app->instance('env', 'local');
    config([
        'app.debug' => true,
        'session.secure' => false,
        'session.encrypt' => false,
        'session.driver' => 'array',
        'session.lifetime' => 0,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
});
