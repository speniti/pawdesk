<?php

declare(strict_types=1);

/**
 * composer.json dichiara le estensioni PHP che il progetto richiede
 * (require + require-dev), ma l'immagine docker le ha solo se la riga
 * `install-php-extensions` le elenca: senza gd (#218) la build production
 * era verde solo per la cache gha dei layer — al primo miss il composer
 * install del target php-deps sarebbe fallito su ext-gd — e il container
 * dev girava la suite con FaviconTest rosso (#260). Il guard incrocia le
 * due fonti così un'estensione aggiunta a composer.json senza il
 * corrispondente install-php-extensions rompe questo test invece di
 * rompere la build (o i test) più avanti. Un'estensione già inclusa
 * nella base si dichiara comunque: esplicito battuto implicito.
 */
test('every composer php extension is installed in the docker image', function () {
    $composer = json_decode(
        (string) file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $extensions = [];
    foreach (array_merge($composer['require'] ?? [], $composer['require-dev'] ?? []) as $package => $constraint) {
        if (preg_match('/^ext-(.+)$/', (string) $package, $matches)) {
            $extensions[] = $matches[1];
        }
    }

    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
    // Ancorato al RUN in testa riga (come i FROM di DockerImagePinningTest):
    // un commento con dentro il comando non conta come installazione. Le
    // estensioni vanno elencate sulla riga RUN, non su continuation.
    preg_match_all('/^\s*RUN\s+install-php-extensions\s+([^\n]+)/m', $dockerfile, $matches);

    $installed = [];
    foreach ($matches[1] as $line) {
        foreach (preg_split('/\s+/', mb_trim($line)) as $extension) {
            $installed[] = $extension;
        }
    }

    $missing = array_diff($extensions, $installed);

    expect($missing)->toBe([]);
});
