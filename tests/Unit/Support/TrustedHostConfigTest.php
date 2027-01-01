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

test('wildcard entries are rejected loudly at boot', function () {
    // Un entry con * verrebbe preg_quotato in un letterale che non matcha
    // MAI un host reale: l'operatore crede di aver fidato i sottodomini e
    // li sta escludendo. Il boot fallisce urlando invece di silenziare.
    TrustedHostConfig::fromString('*.pawdesk.example');
})->throws(
    RuntimeException::class,
    'TRUSTED_HOSTS entries must be exact hostnames (no wildcards)',
);

test('regex metacharacters are escaped, not interpreted', function () {
    // Un entry come 'pawdesk.example.com ' con punti resta un punto
    // letterale: la conversione è preg_quote + anchor, nessun pattern
    // arbitrary entra in setTrustedHosts.
    expect(TrustedHostConfig::fromString('app.pawdesk.example'))
        ->toBe(['^app\\.pawdesk\\.example$']);
});
