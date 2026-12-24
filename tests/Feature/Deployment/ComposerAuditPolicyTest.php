<?php

declare(strict_types=1);

/**
 * Il guard impedisce che gli ignore di advisory in composer.json diventino
 * permanenti o eccessivi (#281, review security del 24/12/2026):
 * - solo ignore-id per singolo advisory — la forma per package sopprimerebbe
 *   qualunque advisory futuro sul pacchetto, sia nell'audit sia nel solver;
 * - ogni entry cita una issue di tracking (#N) nella reason, perché Composer
 *   non avvisa quando un ID ignorato non serve più e Dependabot non tocca
 *   la policy;
 * - l'entry openspout vive solo mentre il lock è nel range affetto: se il
 *   fix arriva (>=5.16.1) o il pacchetto esce dal grafo, la entry va
 *   rimossa (#282).
 */
test('the composer advisory ignores stay scoped, tracked and necessary', function () {
    $config = json_decode(
        (string) file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    // La policy vive dentro config (il composer config CLI la scrive lì).
    $advisories = $config['config']['policy']['advisories'] ?? [];

    expect($advisories)->not->toHaveKey('ignore');

    $ignores = $advisories['ignore-id'] ?? [];

    foreach ($ignores as $advisoryId => $reason) {
        // La chiave deve essere un ID advisory, non un nome package: un
        // package dentro ignore-id è ignorato da Composer per TUTTE le
        // versioni e qualunque advisory (Auditor + IgnorePackageRule).
        expect($advisoryId)->toMatch('/^(PKSA|CVE|GHSA)-[A-Za-z0-9._:-]+$/')
            ->and(is_string($reason))->toBeTrue()
            ->and(preg_match('/#\d+/', is_string($reason) ? $reason : ''))->toBe(1);
    }

    if (! array_key_exists('PKSA-fzw3-cjhk-3239', $ignores)) {
        return;
    }

    // La entry openspout (#281) ha senso solo mentre il lock porta una
    // versione nel range affetto da GHSA-84qc-g7hh-cwgg (>=3.4.0,<=5.16.0):
    // versione fixata o pacchetto sparito = ignore stale → rimuoverla (#282).
    $lock = json_decode(
        (string) file_get_contents(base_path('composer.lock')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $openspout = collect($lock['packages'] ?? [])
        ->firstWhere('name', 'openspout/openspout');

    expect($openspout)->not->toBeNull()
        ->and(version_compare(mb_ltrim($openspout['version'] ?? '', 'v'), '5.16.1', '<'))
        ->toBeTrue();
});
