<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

function productionComposeServices(): array
{
    $parsed = Yaml::parseFile(__DIR__.'/../../docker-compose.prod.yml');
    assert(is_array($parsed));

    /** @var array<string, mixed> $services */
    $services = $parsed['services'] ?? [];

    return $services;
}

test('the production compose stack forces production env on every service', function () {
    $services = productionComposeServices();

    expect(array_keys($services))->toContain('app', 'worker', 'scheduler');

    foreach ($services as $name => $service) {
        // environment: batte env_file:, quindi l'override esplicito ha la
        // precedenza anche se il .env (tab Environment di Dokploy) dovesse
        // portare i valori di sviluppo (#73). La stringa "0" e non il bool
        // YAML è voluta: (bool) "0" è false anche per un getenv() ingenuo.
        // Anche SESSION_SECURE_COOKIE e SESSION_ENCRYPT sono forzati su
        // tutti e 3 i servizi (stringa "true" → bool true in Laravel Env)
        // perché worker e scheduler eseguono app:check-production-config
        // all'avvio in modo bloccante (#157).
        expect($service['environment'])
            ->APP_ENV->toBe('production', "service {$name}")
            ->APP_DEBUG->toBe('0', "service {$name}")
            ->SESSION_SECURE_COOKIE->toBe('true', "service {$name}")
            ->SESSION_ENCRYPT->toBe('true', "service {$name}")
            // Il driver database è prerequisito della revoca di sessioni #159:
            // con qualunque altro driver l'SQL di SessionRevocation sarebbe un
            // no-op silenzioso.
            ->SESSION_DRIVER->toBe('database', "service {$name}")
            ->SESSION_LIFETIME->toBe('1440', "service {$name}");
    }
});

test('every production service wires the production config guard', function () {
    $services = productionComposeServices();

    // Anti-drift: se la guardia venisse rimossa da qualunque servizio il
    // pin fallisce (healthcheck di app, command di worker e scheduler).
    expect(implode(' ', (array) $services['app']['healthcheck']['test']))
        ->toContain('app:check-production-config');

    foreach (['worker', 'scheduler'] as $name) {
        expect(implode(' ', (array) $services[$name]['command']))
            ->toContain('app:check-production-config')
            // exec mantiene i segnali sul processo artisan (shutdown grazioso).
            ->toContain('exec php artisan');
    }
});

test('the docker compose stack pins SESSION_LIFETIME to the 24h idle window', function () {
    // Criterio di accettazione #158: finestra di inattività 24h in prod. La
    // sliding window di Laravel non è verificabile con SESSION_DRIVER=array
    // nei feature test (lifetime non applicato, gc no-op): il pin qui è la
    // copertura diretta del criterio (review test-automator 03/12/2026, I5).
    foreach (productionComposeServices() as $name => $service) {
        expect($service['environment'])
            ->SESSION_LIFETIME->toBe('1440', "service {$name}");
    }
});
