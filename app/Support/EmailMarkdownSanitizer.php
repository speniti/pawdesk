<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Neutralizza la sintassi markdown inline nei valori interpolati nei
 * template email (#290). Le notifiche passano per Markdown::parse() prima
 * dell'invio: un nome «[Clicca qui](https://evil.example)» (maxLength 255,
 * nessun vincolo di charset) diventava un link reale nel body — canale di
 * phishing indiretto verso i clienti del salone.
 *
 * La strategia è l'escape backslash CommonMark dei caratteri che attivano
 * sintassi inline o che rompono il layout delle tabelle: il parser li rende
 * letterali e lo sfuggito sopravvive a {{ }} di Blade (e() non tocca il
 * backslash) e alla text part (renderText non esegue il parser). Nell'HTML
 * il valore resta identico: zero perdita di contenuto, anche per nomi
 * legitimi come «Lenny (Sons)».
 *
 * Fuori perimetro: «#», «+», «-», «.» e «>» sono attivi solo a inizio riga
 * (o come blockquote, già neutralizzato dall'escape HTML di Blade) e
 * compaiono legittimamente in nomi, email e orari — sfuggirli sporcherebbe
 * la text part senza chiudere alcun vettore dei template attuali, dove
 * nessun valore è interpolato a inizio riga.
 */
final class EmailMarkdownSanitizer
{
    private const ACTIVE_CHARS = '/[\\[\\]()!*_`~|\\\\]/u';

    public static function plain(string $value): string
    {
        return preg_replace_callback(
            self::ACTIVE_CHARS,
            static fn (array $match): string => '\\'.$match[0],
            $value,
        );
    }
}
