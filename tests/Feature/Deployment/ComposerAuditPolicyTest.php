<?php

declare(strict_types=1);

/**
 * Il guard impedisce che le suppression di advisory in composer.json diventino
 * permanenti o eccessive (#281, review security del 24/12/2026):
 * - solo ignore-id per singolo advisory — la forma per package sopprimebbe
 *   qualunque advisory futuro sul pacchetto, sia nell'audit sia nel solver;
 * - ogni entry cita una issue di tracking (#N) nella reason, perché Composer
 *   non avvisa quando un ID ignorato non corrisponde più a nulla e
 *   Dependabot non tocca la policy.
 *
 * Con policy.advisories presente le chiavi legacy (config.audit.ignore,
 * ignore-severity, …) restano inerti — tranne ignore-unreachable, onorato
 * in entrambi i rami; SENZA policy.advisories — lo stato dal #282 —
 * Composer cade sul ramo legacy e onora anche ignore, ignore-severity e
 * block-insecure: per package, senza reason, e fuori dal content-hash del
 * lock, quindi senza traccia in un diff.
 *
 * Storia: l'entry PKSA-fzw3-cjhk-3239 (openspout, #281) è stata rimossa da
 * #282 — openspout ha backportato il fix nella 4.33.1 (già nel lock) e il
 * feed ha smesso di matchare il lock, lasciando l'entry muta. Un check
 * statico di "necessità" non è possibile senza interrogare il feed: la
 * ragion d'essere di ogni entry va rivalutata a mano alla sua issue.
 */
function composerAdvisoryPolicyViolations(array $advisories): array
{
    $violations = [];

    if (array_key_exists('ignore', $advisories)) {
        $violations[] = 'Usa ignore-id per singolo advisory: la forma "ignore" per package sopprime qualunque advisory futuro sul pacchetto.';
    }

    foreach ($advisories['ignore-id'] ?? [] as $advisoryId => $reason) {
        // La chiave deve essere un ID advisory, non un nome package: un
        // package dentro ignore-id è ignorato da Composer per TUTTE le
        // versioni e qualunque advisory (Auditor + IgnorePackageRule).
        if (! preg_match('/^(PKSA|CVE|GHSA)-[A-Za-z0-9._:-]+$/', (string) $advisoryId)) {
            $violations[] = "\"$advisoryId\" non è un ID advisory (PKSA|CVE|GHSA): è una soppressione per package.";
        }

        if (! is_string($reason) || ! preg_match('/#\d+/', $reason)) {
            $violations[] = "La reason di \"$advisoryId\" deve citare la issue di tracking (#N).";
        }
    }

    return $violations;
}

test('the composer advisory suppression stays scoped and tracked', function () {
    $config = json_decode(
        (string) file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $audit = $config['config']['audit'] ?? [];
    $policy = $config['config']['policy'] ?? [];

    // Forme legacy che Composer onora quando manca policy.advisories:
    // ignore per package senza reason, disattivazione totale della policy
    // e nessuna traccia nel content-hash del lock. ignore-unreachable è
    // onorato in entrambi i rami.
    expect($audit)->not->toHaveKey('ignore')
        ->and($audit)->not->toHaveKey('ignore-severity')
        ->and($audit)->not->toHaveKey('ignore-unreachable')
        ->and($audit)->not->toHaveKey('block-insecure')
        ->and($policy === false)->toBeFalse()
        ->and(is_array($policy) ? $policy : [])->not->toHaveKey('ignore-unreachable');

    $advisories = is_array($policy) ? ($policy['advisories'] ?? []) : [];

    expect($advisories)->toBeArray();

    foreach (['ignore', 'ignore-severity', 'audit', 'block', 'block-insecure'] as $legacyKey) {
        expect($advisories)->not->toHaveKey($legacyKey);
    }

    expect(composerAdvisoryPolicyViolations($advisories))->toBe([]);
});

test('the advisory entry rules catch malformed suppression shapes', function (array $advisories, int $expectedViolations) {
    expect(composerAdvisoryPolicyViolations($advisories))->toHaveCount($expectedViolations);
})->with([
    'ignore per-package' => [['ignore' => ['openspout/openspout' => '*']], 1],
    'package name in ignore-id' => [['ignore-id' => ['openspout/openspout' => 'tracciato in #282']], 1],
    'reason senza issue' => [['ignore-id' => ['PKSA-xfng-ksst-nh51' => 'motivo senza tracking']], 1],
    'reason non stringa' => [['ignore-id' => ['PKSA-xfng-ksst-nh51' => null]], 1],
    'entry valida' => [['ignore-id' => ['PKSA-xfng-ksst-nh51' => 'motivo con #282']], 0],
    'una valida e una malformata' => [['ignore-id' => ['PKSA-xfng-ksst-nh51' => '#1', 'ghsb-malformata' => '#2']], 1],
]);
