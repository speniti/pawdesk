<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Monthly revenue summary as a CSV string for the Fatturato export (#259).
 * Deliberately a pure string builder — the caller resolves tenant, year and
 * amounts, this class only knows the spreadsheet dialect: UTF-8 with BOM,
 * semicolon separator and decimal comma (the pair Excel Italia parses as a
 * number without import settings), CRLF lines per RFC 4180. Amounts carry
 * no currency symbol — the header column already says € — so every cell
 * stays machine-parseable.
 */
final class RevenueCsv
{
    private const MONTH_LABELS = [
        1 => 'Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno',
        'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre',
    ];

    /**
     * @param  array<int, int>  $monthlyCents  Revenue per month, keys 1-12.
     */
    public static function build(array $monthlyCents): string
    {
        $rows = [['Mese', 'Fatturato (€)']];

        foreach (self::MONTH_LABELS as $month => $label) {
            $rows[] = [$label, self::formatAmount($monthlyCents[$month] ?? 0)];
        }

        // Il totale somma SOLO i mesi conosciuti: una chiave fuori range
        // nell'array grezzo (input malformato) non deve finire nel totale
        // senza comparire in nessuna riga — Totale ≠ somma righe è il bug
        // peggiore da mascherare in un foglio contabile.
        $rows[] = ['Totale', self::formatAmount(array_sum(array_intersect_key($monthlyCents, self::MONTH_LABELS)))];

        $lines = array_map(
            static fn (array $row): string => implode(';', $row),
            $rows,
        );

        // Il BOM davanti alla prima riga: Excel legge UTF-8 solo se esplicito.
        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    private static function formatAmount(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }
}
