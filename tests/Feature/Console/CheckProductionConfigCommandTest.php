<?php

declare(strict_types=1);

test('fails when debug mode is enabled in production', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => true,
        'session.encrypt' => true,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT');
});

test('fails when session secure cookie is not strictly true in production', function (mixed $value) {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => $value,
        'session.encrypt' => true,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_ENCRYPT');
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
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('SESSION_SECURE_COOKIE');
})->with([
    'unset (null)' => [null],
    'disabled (false)' => [false],
    'string "0"' => ['0'],
    'string "1"' => ['1'],
    'empty string' => [''],
    'string "true"' => ['true'],
]);

test('reports all production configuration problems in a single run', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => true,
        'session.secure' => false,
        'session.encrypt' => false,
    ]);

    $this->artisan('app:check-production-config')
        ->assertFailed()
        ->expectsOutputToContain('APP_DEBUG')
        ->expectsOutputToContain('SESSION_SECURE_COOKIE')
        ->expectsOutputToContain('SESSION_ENCRYPT');
});

test('passes cleanly when production config is hardened', function () {
    $this->app->instance('env', 'production');
    config([
        'app.debug' => false,
        'session.secure' => true,
        'session.encrypt' => true,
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
    ]);

    $this->artisan('app:check-production-config')
        ->assertSuccessful()
        ->doesntExpectOutput();
});
