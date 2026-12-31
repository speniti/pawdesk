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
 * backslash). Nell'HTML il valore resta identico: zero perdita di
 * contenuto, anche per nomi legitimi come «Lenny (Sons)». Nella text part
 * (renderText non esegue il parser) gli escape restano VISIBILI — trade-off
 * accettato, l'HTML è la parte mostrata dai client di default.
 *
 * Fuori perimetro: «#», «+», «-», «.» e «>» sono attivi solo a inizio riga
 * e compaiono legittimamente in nomi, email e orari («+39…», «3.30») —
 * sfuggirli sporcherebbe la text part per nulla in cambio. Il vincolo
 * «mai interpolati a inizio riga» vale per i template blade
 * (resources/views/emails/**); le line() delle MailMessage fluent invece
 * partono a colonna 0 (le introLines sono righe isolate): un nome multilinea
 * con «\n# heading» deformerebbe il layout — residuo COSMETICO, nessun link
 * possibile; la mitigazione strutturale (validazione newline sui form) è la
 * follow-up #317. «~» è inerte oggi (Strikethrough non è registrata nel
 * converter di Laravel) e resta escapato per difesa in profondità. Corner
 * di fidelity: «Fido\[» rende «Fido[» — il framework consuma la sequenza
 * str_replace('\[', '[') post-parse, senza re-parsing (inerte).
 */
final class EmailMarkdownSanitizer
{
    private const ACTIVE_CHARS = '/[\\[\\]()!*_`~|\\\\]/';

    public static function plain(string $value): string
    {
        return preg_replace_callback(
            self::ACTIVE_CHARS,
            static fn (array $match): string => '\\'.$match[0],
            $value,
        );
    }
}
