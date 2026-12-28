<?php

declare(strict_types=1);

/**
 * composer.json dichiara le estensioni PHP che il progetto richiede
 * (require + require-dev), ma l'immagine docker le ha solo se la riga
 * `install-php-extensions` le elenca: senza gd il container dev girava la
 * suite con FaviconTest rosso (#260), e le require-dev non sono verificate
 * né dal composer install --no-dev del target php-deps né dai job
 * composer/pest di CI (runner con gd preinstallato) — il guard è l'unica
 * rete per le estensioni dichiarate dal progetto (#218). La copertura è
 * monodirezionale sulle dichiarazioni root: i requisiti transitivi non-dev
 * li presidia la build production in CI, la base è coperta dal pin al
 * digest. Un'estensione già inclusa nella base si dichiara comunque:
 * esplicito battuto implicito.
 */
test('every composer php extension is installed in the docker image', function () {
    $composer = json_decode(
        (string) file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $extensions = [];
    foreach (array_merge(array_keys($composer['require'] ?? []), array_keys($composer['require-dev'] ?? [])) as $package) {
        if (preg_match('/^ext-(.+)$/', (string) $package, $matches)) {
            $extensions[] = $matches[1];
        }
    }

    $lines = file(base_path('Dockerfile'), FILE_IGNORE_NEW_LINES);
    expect($lines)->toBeArray();

    // Il container dev monta il target `dev` (docker-compose.override.yml):
    // contano solo le righe RUN dei suoi antenati e di esso — un
    // install-php-extensions fuori da quella catena lascerebbe il container
    // locale comunque senza l'estensione.
    $fromPattern = '/^\s*FROM\s+(?:--[^\s]+\s+)?(\S+)(?:\s+AS\s+(\S+))?/i';

    $stageBase = [];
    foreach ($lines as $line) {
        if (preg_match($fromPattern, $line, $matches)) {
            $stageBase[$matches[2] ?? ''] = $matches[1];
        }
    }

    $inherited = ['dev'];
    $cursor = 'dev';
    while (isset($stageBase[$cursor]) && array_key_exists($stageBase[$cursor], $stageBase)) {
        $cursor = $stageBase[$cursor];
        $inherited[] = $cursor;
    }

    $installed = [];
    $currentStage = null;
    foreach ($lines as $line) {
        if (preg_match($fromPattern, $line, $matches)) {
            $currentStage = $matches[2] ?? null;

            continue;
        }

        if (! in_array($currentStage, $inherited, true)) {
            continue;
        }

        // Ancorato al RUN in testa riga (come i FROM di DockerImagePinningTest):
        // un commento con dentro il comando non conta come installazione, e
        // nemmeno un commento shell a fine riga. Le estensioni vanno elencate
        // sulla riga RUN, non su continuation.
        if (! preg_match('/^\s*RUN\s+install-php-extensions\s+([^\n]+)/i', $line, $matches)) {
            continue;
        }

        foreach (preg_split('/\s+/', mb_trim((string) preg_replace('/\s+#.*$/', '', $matches[1]))) as $extension) {
            // Token di estensione: scarta flag e residui.
            if (preg_match('/^[a-z0-9_]+$/', $extension)) {
                $installed[] = $extension;
            }
        }
    }

    $missing = array_diff($extensions, $installed);

    expect($missing)->toBe([]);
});
