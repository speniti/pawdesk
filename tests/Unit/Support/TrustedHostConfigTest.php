<?php

declare(strict_types=1);

use App\Support\TrustedHostConfig;

test('parses a comma separated TRUSTED_HOSTS into anchored patterns', function () {
    // Ogni entry è un hostname ESATTO: convertito in regex ancorata — la
    // forma ^host$ è quella che Symfony ottimizza con hash lookup (vedi
    // Request::setTrustedHosts) e non ammette sotto-host o superstringhe.
    expect(TrustedHostConfig::fromString('pawdesk.staging.example, pawdesk.example '))
        ->toBe(['^pawdesk\\.staging\\.example$', '^pawdesk\\.example$']);
});

test('an empty or whitespace-only TRUSTED_HOSTS yields no patterns', function () {
    // Feature off: dev/CI senza configurazione restano senza restrizioni
    // (stessa semantica di TRUSTED_PROXIES vuoto).
    expect(TrustedHostConfig::fromString(''))->toBe([])
        ->and(TrustedHostConfig::fromString('  '))->toBe([]);
});

test('entries outside the hostname grammar are rejected loudly at boot', function () {
    // Wildcard, porte, schemi e metacaratteri: preg_quote li trasformerebbe
    // in letterali che non matchano MAI un host reale — l'operatore crede
    // di aver fidato domini che sta escludendo. Il boot fallisce urlando
    // invece di silenziare (re-review #197: grammatica al posto del solo
    // reject wildcard).
    foreach (['*.pawdesk.example', 'pawdesk.example:8080', 'pawdesk.example|evil.test'] as $entry) {
        TrustedHostConfig::fromString($entry);
    }
})->throws(
    RuntimeException::class,
    'TRUSTED_HOSTS entries must be plausible hostnames',
);

test('single-label hosts like localhost are accepted', function () {
    // Il healthcheck del compose invia Host: localhost: localhost deve
    // poter essere dichiarato (senza di lui worker e scheduler non partono
    // — re-review #197, security-engineer).
    expect(TrustedHostConfig::fromString('localhost'))->toBe(['^localhost$']);
});

test('regex metacharacters are escaped, not interpreted', function () {
    // I punti restano punti letterali: la conversione è preg_quote + anchor,
    // nessun pattern arbitrary entra in setTrustedHosts.
    expect(TrustedHostConfig::fromString('app.pawdesk.example'))
        ->toBe(['^app\\.pawdesk\\.example$']);
});

test('forServedHosts appends the application url host to the declared ones', function () {
    // #197 (re-review): l'host di APP_URL è il dominio canonico servito
    // (forceRootUrl pina tutti gli URL su di lui) — auto-appeso quando
    // manca, così l'operatore non può escluderlo per errore seguendo la
    // guidance.
    expect(TrustedHostConfig::forServedHosts('pawdesk.example', 'https://app.pawdesk.example'))
        ->toBe(['^pawdesk\\.example$', '^app\\.pawdesk\\.example$']);
});

test('forServedHosts does not duplicate the application url host', function () {
    expect(TrustedHostConfig::forServedHosts('app.pawdesk.example', 'https://app.pawdesk.example'))
        ->toBe(['^app\\.pawdesk\\.example$']);
});

test('forServedHosts keeps the feature off when TRUSTED_HOSTS is empty', function () {
    // Nessun pattern implicito con la variabile vuota (ruling: vuoto =
    // feature off, dev/CI invariati).
    expect(TrustedHostConfig::forServedHosts('', 'https://app.pawdesk.example'))->toBe([]);
});
