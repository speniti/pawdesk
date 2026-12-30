<?php

declare(strict_types=1);

/**
 * Rilevatore di entry ignore-id stale (#292): Composer non avvisa quando un
 * ID in config.policy.advisories.ignore-id non matcha più nessun advisory sul
 * lock — l'entry muta dell'openspout (#281, rimossa da #282) è il precedente.
 * Nel JSON di composer audit gli advisory ignorati perché ANCORA matchanti
 * compaiono nell'output; un ID ignorato assente è una entry muta → exit 1
 * con l'elenco.
 *
 * La ricerca è str_contains sul JSON raw: tollerante ai cambi di struttura
 * dell'output tra versioni di Composer.
 */

$config = json_decode((string) file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$ignored = $config['config']['policy']['advisories']['ignore-id'] ?? [];

if ($ignored === []) {
    echo "Nessuna entry ignore-id nella policy: rilevatore stale non applicabile.\n";
    exit(0);
}

$auditJson = (string) shell_exec('composer audit --locked --format=json --no-interaction 2>/dev/null');

$stale = array_keys(array_filter(
    $ignored,
    static fn (string $reason, string $id): bool => ! str_contains($auditJson, $id),
    ARRAY_FILTER_USE_BOTH,
));

if ($stale !== []) {
    echo "Entry ignore-id stale (nessun advisory sul lock le matcha più): ".implode(', ', $stale)."\n";
    echo "Rimuovi le entry da composer.json o verifica la issue di tracking.\n";
    exit(1);
}

echo "Tutte le entry ignore-id matchano ancora advisory sul lock.\n";
