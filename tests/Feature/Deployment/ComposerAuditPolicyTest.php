<?php

declare(strict_types=1);

/**
 * Il guard impedisce che gli ignore di advisory in composer.json diventino
 * permanenti o eccessivi (#281, review security del 24/12/2026):
 * - solo ignore-id per singolo advisory — la forma per package sopprimerebbe
 *   qualunque advisory futuro sul pacchetto, sia nell'audit sia nel solver;
 * - ogni entry cita una issue di tracking (#N) nella reason, perché Composer
 *   non avvisa quando un ID ignorato non corrisponde più a nulla e
 *   Dependabot non tocca la policy.
 *
 * Storia: l'entry PKSA-fzw3-cjhk-3239 (openspout, #281) è stata rimossa da
 * #282 — openspout ha backportato il fix nella 4.33.1 (già nel lock) e il
 * feed ha smesso di matchare il lock, lasciando l'entry muta. La policy oggi
 * è vuota: qualunque futura entry deve nascere scoped e tracciata. Un
 * check statico di "necessità" non è possibile senza interrogare il feed,
 * quindi la ragion d'essere di ogni entry va rivalutata a mano alla sua
 * issue di tracking.
 */
test('the composer advisory ignores stay scoped and tracked', function () {
    $config = json_decode(
        (string) file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    // La policy vive dentro config (il composer config CLI la scrive lì).
    $advisories = $config['config']['policy']['advisories'] ?? [];

    expect($advisories)->not->toHaveKey('ignore');

    foreach ($advisories['ignore-id'] ?? [] as $advisoryId => $reason) {
        // La chiave deve essere un ID advisory, non un nome package: un
        // package dentro ignore-id è ignorato da Composer per TUTTE le
        // versioni e qualunque advisory (Auditor + IgnorePackageRule).
        expect($advisoryId)->toMatch('/^(PKSA|CVE|GHSA)-[A-Za-z0-9._:-]+$/')
            ->and(is_string($reason))->toBeTrue()
            ->and(preg_match('/#\d+/', is_string($reason) ? $reason : ''))->toBe(1);
    }
});
