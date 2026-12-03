<?php

declare(strict_types=1);

test('fails when debug mode is enabled in production', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_LIFETIME');
});

test('fails when session secure cookie is not strictly true in production', function (mixed $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => $value,
        'session.encrypt' => true,
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('SESSION_LIFETIME');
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
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_LIFETIME');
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
        'session.lifetime' => $value,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_LIFETIME')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT');
})->with([
    'unset (null)' => [null],
    'zero' => [0],
    'negative' => [-10],
    'string "1440"' => ['1440'],
    'above 24h cap (1441)' => [1441],
    '30 days (43200)' => [43200],
]);

test('reports all production configuration problems in a single run', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => false,
        'session.encrypt' => false,
        'session.lifetime' => 43200,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->expectsOutputToContain('SESSION_LIFETIME');
});

test('passes cleanly when production config is hardened', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
        'session.lifetime' => 1440,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
});

test('skips production checks outside production', function () {
    $this->app->instance('env', 'local');
    config([
        'app.debug' => true,
        'session.secure' => false,
        'session.encrypt' => false,
        'session.lifetime' => 0,
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
});
