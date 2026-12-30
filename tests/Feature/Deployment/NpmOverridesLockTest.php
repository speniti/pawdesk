<?php

declare(strict_types=1);

/**
 * Le overrides npm (#297) sono soppressioni dirette del range dichiarato dai
 * consumer: se una rigenerazione del lock le degrada (o le rimuove), gli
 * advisory chiuse — glob #5, minimatch #1/#6 — potrebbero riaprirsi senza
 * alcun avviso. Il pin verifica che ogni override root produca nel lock una
 * versione che soddisfi il constraint forzato. Il rilevatore di advisory è il
 * job schedulato (`security-audit.yml`): qui si pina la coerenza
 * dichiarazione ↔ lock.
 *
 * Semver minimal: i constraint usati sono «^M.m.p» (floor + major bloccato) o
 * «M.m.p» esatto. Un formato diverso deve far fallire il test, non passare
 * silenziosamente — l'update del check è parte dell'operazione.
 */
function npmConstraintSatisfied(string $version, string $constraint): bool
{
    if (preg_match('/^\^(\d+)\.(\d+)\.(\d+)$/', $constraint, $m) === 1) {
        [$floorMajor, $floorMinor, $floorPatch] = array_map(intval(...), array_slice($m, 1));

        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $v) !== 1) {
            return false;
        }

        [$major, $minor, $patch] = array_map(intval(...), array_slice($v, 1));

        // Semantica npm del caret: su 0.x blocca anche il minor (su 0.0.x
        // il patch) — il major-blocco semplice sarebbe più largo del range
        // reale e farebbe false-pass su un pin di sicurezza.
        if ($floorMajor === 0) {
            if ($floorMinor === 0) {
                // npm: ^0.0.3 ammette ESATTAMENTE 0.0.3 (nessun patch oltre).
                return $major === 0 && $minor === 0 && $patch === $floorPatch;
            }

            return $major === 0 && $minor === $floorMinor && $patch >= $floorPatch;
        }

        return $major === $floorMajor
            && ($minor > $floorMinor || ($minor === $floorMinor && $patch >= $floorPatch));
    }

    if (preg_match('/^\d+\.\d+\.\d+$/', $constraint) === 1) {
        return $version === $constraint;
    }

    return false;
}

test('the 0.0.x caret floor admits exactly the pinned patch (npm semantics)', function (string $version, bool $expected) {
    expect(npmConstraintSatisfied($version, '^0.0.3'))->toBe($expected);
})->with([
    'esatto 0.0.3' => ['0.0.3', true],
    'patch successivo 0.0.4' => ['0.0.4', false],
    'minor successivo 0.1.0' => ['0.1.0', false],
]);

test('every npm override is respected by the lock at its forced floor', function () {
    $packageJson = json_decode(
        (string) file_get_contents(base_path('package.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $lock = json_decode(
        (string) file_get_contents(base_path('package-lock.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    // Le overrides sono la rete della #297 (glob: alert #5; minimatch: alert
    // #1/#6/#7): se il campo viene svuotato o rimosso, gli alert riaprono.
    expect($packageJson['overrides'] ?? [])->not->toBe([]);

    foreach ($packageJson['overrides'] as $name => $constraint) {
        $version = $lock['packages']["node_modules/$name"]['version'] ?? null;

        expect($version)->toBeString("L'override \"$name\" non ha alcuna istanza nel lock")
            ->and(npmConstraintSatisfied((string) $version, (string) $constraint))->toBeTrue(
                "L'override \"$name\" ($constraint) non è rispettata dal lock: la versione installata è $version",
            );
    }
});
