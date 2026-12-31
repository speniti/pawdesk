<?php

declare(strict_types=1);

/**
 * Il workflow schedulato è l'unica rete per gli audit fuori dal perimetro
 * per-PR (#292): non gira su pull_request, quindi nessuna CI lo esercita —
 * questo guard è l'unico modo per pinnare il suo contenuto.
 *
 * La ruling del 30/12/2026: il job npm di ci.yml resta prod-only
 * («--omit=dev» — gli advisory dev-only rosserebbero ogni PR aperta: 3 su
 * minimatch a dicembre) mentre il FULL audit (anche dev) gira qui,
 * fail-loud 1×/settimana. Il job composer ospita anche il rilevatore di
 * entry ignore-id stale (#292): Composer non avvisa quando un ID ignorato
 * non matcha più nessun advisory sul lock.
 */
test('the scheduled security audit runs the full npm audit including dev dependencies', function () {
    $workflow = file_get_contents(base_path('.github/workflows/security-audit.yml'));
    expect($workflow)->toBeString();

    // Job npm dedicato con l'audit completo del lock (dev incluso): senza
    // «--omit=dev», che resta il perimetro del job per-PR in ci.yml.
    expect(preg_match('/^  npm-audit:\s*$/m', $workflow))->toBe(1)
        ->and(preg_match('/npm audit --package-lock-only/m', $workflow))->toBe(1)
        ->and($workflow)->not->toContain('--omit=dev');
});

test('the scheduled security audit fails on stale composer ignore-id entries', function () {
    $workflow = file_get_contents(base_path('.github/workflows/security-audit.yml'));
    expect($workflow)->toBeString();

    // Rilevatore stale (#292): se config.policy.advisories.ignore-id non è
    // vuoto, ogni ID deve comparire nell'output JSON di composer audit (gli
    // advisory ignorati perché ancora matchanti il lock); un ID assente è
    // una entry muta → exit 1 con l'elenco. La logica vive nello script
    // dedicato: il workflow lo invoca, il guard pina il collegamento.
    expect(preg_match('/Ignore-Id Stale Detector/m', $workflow))->toBe(1)
        ->and(preg_match('/php \.github\/scripts\/stale-ignore-id\.php/m', $workflow))->toBe(1)
        // N3: la presenza di «Composer Audit» è pinnata prima del confronto
        // d'ordine — senza il preg, uno step rinominato/rimosso renderebbe
        // il guard vacuo (int > false è true in PHP 8).
        ->and(preg_match('/Composer Audit/m', $workflow))->toBe(1)
        // L'ordine dei step è ciò che rende irraggiungibile il mislabeling
        // «stale» per un feed giù: il Composer Audit fallisce PRIMA che il
        // detector registri la sua callback.
        ->and(mb_strpos($workflow, 'Ignore-Id Stale Detector'))
        ->toBeGreaterThan(mb_strpos($workflow, 'Composer Audit'));

    $detector = file_get_contents(base_path('.github/scripts/stale-ignore-id.php'));
    expect($detector)->toBeString()
        ->and(preg_match('/composer audit --locked --format=json --no-interaction/m', $detector))->toBe(1)
        ->and(preg_match('/ignore-id/m', $detector))->toBe(1)
        ->and(preg_match('/exit\(1\)/m', $detector))->toBe(1);
});

test('the per-pr ci composer job has the explicit fail-loud locked audit', function () {
    $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
    expect($ci)->toBeString();

    // composer install --audit è fail-open su errore di rete verso il feed
    // (exit 0 riprodotto su Composer 2.11.4): l'audit esplicito --locked è
    // fail-loud anche con il feed irraggiungibile.
    expect(preg_match('/composer audit --locked --no-interaction/m', $ci))->toBe(1);
});

test('the per-pr ci npm job stays prod-only by ruling', function () {
    $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
    expect($ci)->toBeString();

    // Ruling #292: gli advisory dev-only non rossano le PR (il full audit
    // è nel workflow schedulato). Il full audit NON deve filtrare in ci.yml.
    expect(preg_match('/npm audit --omit=dev/m', $ci))->toBe(1)
        ->and($ci)->not->toContain('--package-lock-only');
});

test('the per-pr docker job scans the production image with trivy', function () {
    // #286: nessuno scansionava l'immagine docker — il job fa solo la build
    // e security-audit.yml copre solo composer. Trivy va pinato a digest
    // come le altre action (#74), alla versione 0.77.0 del probe ruling
    // (il default bundled della action è 0.70.0: probe e CI
    // apples-to-apples) e scansiona l'immagine che il job stesso ha
    // appena buildata. scanners esplicito (vuln,secret): il default della
    // CLI include il secret scan — rete gratuita su un COPY . . — pinnato
    // perché un cambio di default tra versioni non alteri il comportamento
    // in silenzio.
    $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
    expect($ci)->toBeString();

    expect(preg_match('/aquasecurity\/trivy-action@ed142fd0673e97e23eac54620cfb913e5ce36c25 # v0\.36\.0/m', $ci))->toBe(1)
        ->and(preg_match('/version: v0\.77\.0/m', $ci))->toBe(1)
        ->and(preg_match('/image-ref: pawdesk-ci:\$\{\{ github\.sha \}\}/m', $ci))->toBe(1)
        ->and(preg_match('/severity: HIGH,CRITICAL/m', $ci))->toBe(1)
        ->and(preg_match('/scanners: vuln,secret/m', $ci))->toBe(1)
        ->and(preg_match('/ignore-unfixed: true/m', $ci))->toBe(1)
        // La build carica il tag nel local store: no-op col docker driver,
        // correttiva se il builder diventa container driver (altrimenti lo
        // scan troverebbe solo l'immagine su docker.io).
        ->and(preg_match('/docker buildx build --target production --load /m', $ci))->toBe(1);
});

test('the trivy scan stays report-only by probe ruling', function () {
    // Ruling #286 (probe 31/12/2026): la base al digest pinnato porta 277
    // finding con fix disponibile — 275 HIGH + 2 CRITICAL (271 debian
    // 13.8 + 6 golang frankenphp; i CRITICAL su linux-libc-dev headers,
    // fix upstream) — una policy bloccante rosserebbe la CI fuori dal
    // controllo del repo. Report-only al debutto: NESSUN exit-code nel
    // job docker (la transizione a bloccante è la #320) e gli unfixed
    // restano filtrati.
    $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
    expect($ci)->toBeString();

    expect(preg_match('/ignore-unfixed: true/m', $ci))->toBe(1)
        // Il pin è sul job docker, non sul file intero: un futuro job con
        // un exit-code legittimo non deve rompere il guard, e la forma
        // quotata ('1') deve contare come policy bloccante.
        ->and(mb_substr($ci, (int) mb_strpos($ci, '  docker:')))
        ->not->toMatch("/exit-code:\s*'?\d+'?\s*\$/m");
});
