<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ISO 3166-1 alpha-2 country codes mapped to their Italian names and ITU
 * E.164 dial codes. The list is deliberately static: country names and
 * dial codes are stable data, and an in-repo table keeps the selector
 * dependency-free (#230). Flag emojis are computed from the code via the
 * Unicode regional indicator symbols — on Windows/Chromium they degrade
 * to the ISO letters, which is an accepted trade-off (the country name and
 * dial code are always readable text).
 */
class DialCodes
{
    /** @var array<string, array{0: string, 1: int}> */
    private const CODES = [
        'AD' => ['Andorra', 376],
        'AE' => ['Emirati Arabi Uniti', 971],
        'AF' => ['Afghanistan', 93],
        'AG' => ['Antigua e Barbuda', 1268],
        'AI' => ['Anguilla', 1264],
        'AL' => ['Albania', 355],
        'AM' => ['Armenia', 374],
        'AO' => ['Angola', 244],
        'AR' => ['Argentina', 54],
        'AS' => ['Samoa Americane', 1684],
        'AT' => ['Austria', 43],
        'AU' => ['Australia', 61],
        'AW' => ['Aruba', 297],
        'AZ' => ['Azerbaigian', 994],
        'BA' => ['Bosnia ed Erzegovina', 387],
        'BB' => ['Barbados', 1246],
        'BD' => ['Bangladesh', 880],
        'BE' => ['Belgio', 32],
        'BF' => ['Burkina Faso', 226],
        'BG' => ['Bulgaria', 359],
        'BH' => ['Bahrain', 973],
        'BI' => ['Burundi', 257],
        'BJ' => ['Benin', 229],
        'BM' => ['Bermuda', 1441],
        'BN' => ['Brunei', 673],
        'BO' => ['Bolivia', 591],
        'BR' => ['Brasile', 55],
        'BS' => ['Bahamas', 1242],
        'BT' => ['Bhutan', 975],
        'BW' => ['Botswana', 267],
        'BY' => ['Bielorussia', 375],
        'BZ' => ['Belize', 501],
        // Shared dial codes keep the representative country first, so the
        // split fallback resolves to it on ties (1→US, 7→RU, 44→GB, 39→IT).
        'CD' => ['Repubblica Democratica del Congo', 243],
        'CF' => ['Repubblica Centrafricana', 236],
        'CG' => ['Congo', 242],
        'CH' => ['Svizzera', 41],
        'CI' => ["Costa d'Avorio", 225],
        'CK' => ['Isole Cook', 682],
        'CL' => ['Cile', 56],
        'CM' => ['Camerun', 237],
        'CN' => ['Cina', 86],
        'CO' => ['Colombia', 57],
        'CR' => ['Costa Rica', 506],
        'CU' => ['Cuba', 53],
        'CV' => ['Capo Verde', 238],
        'CW' => ['Curaçao', 599],
        'CY' => ['Cipro', 357],
        'CZ' => ['Repubblica Ceca', 420],
        'DE' => ['Germania', 49],
        'DJ' => ['Gibuti', 253],
        'DK' => ['Danimarca', 45],
        'DM' => ['Dominica', 1767],
        'DO' => ['Repubblica Dominicana', 1809],
        'DZ' => ['Algeria', 213],
        'EC' => ['Ecuador', 593],
        'EE' => ['Estonia', 372],
        'EG' => ['Egitto', 20],
        'ER' => ['Eritrea', 291],
        'ES' => ['Spagna', 34],
        'ET' => ['Etiopia', 251],
        // 358 is shared with Åland: Finland stays first for the tie-break.
        'FI' => ['Finlandia', 358],
        'AX' => ['Isole Åland', 358],
        'FJ' => ['Figi', 679],
        'FK' => ['Isole Falkland', 500],
        'FM' => ['Micronesia', 691],
        'FO' => ['Isole Fær Øer', 298],
        'FR' => ['Francia', 33],
        'GA' => ['Gabon', 241],
        'GB' => ['Regno Unito', 44],
        'GD' => ['Grenada', 1473],
        'GE' => ['Georgia', 995],
        'GF' => ['Guyana francese', 594],
        'GG' => ['Guernsey', 44],
        'GH' => ['Ghana', 233],
        'GI' => ['Gibilterra', 350],
        'GL' => ['Groenlandia', 299],
        'GM' => ['Gambia', 220],
        'GN' => ['Guinea', 224],
        // 590 is shared with Saint-Barthélemy and Saint-Martin: Guadeloupe
        // stays first for the tie-break.
        'GP' => ['Guadalupa', 590],
        'BL' => ['Saint-Barthélemy', 590],
        'MF' => ['Saint-Martin', 590],
        'GQ' => ['Guinea Equatoriale', 240],
        'GR' => ['Grecia', 30],
        'GT' => ['Guatemala', 502],
        'GU' => ['Guam', 1671],
        'GW' => ['Guinea-Bissau', 245],
        'GY' => ['Guyana', 592],
        'HK' => ['Hong Kong', 852],
        'HN' => ['Honduras', 504],
        'HR' => ['Croazia', 385],
        'HT' => ['Haiti', 509],
        'HU' => ['Ungheria', 36],
        'ID' => ['Indonesia', 62],
        'IE' => ['Irlanda', 353],
        'IL' => ['Israele', 972],
        'IM' => ['Isola di Man', 44],
        'IN' => ['India', 91],
        'IQ' => ['Iraq', 964],
        'IR' => ['Iran', 98],
        'IS' => ['Islanda', 354],
        'IT' => ['Italia', 39],
        'JE' => ['Jersey', 44],
        'JM' => ['Giamaica', 1876],
        'JO' => ['Giordania', 962],
        'JP' => ['Giappone', 81],
        'KE' => ['Kenya', 254],
        'KG' => ['Kirghizistan', 996],
        'KH' => ['Cambogia', 855],
        'KI' => ['Kiribati', 686],
        'KM' => ['Comore', 269],
        'KN' => ['Saint Kitts e Nevis', 1869],
        'KP' => ['Corea del Nord', 850],
        'KR' => ['Corea del Sud', 82],
        'KW' => ['Kuwait', 965],
        'KY' => ['Isole Cayman', 1345],
        // 7 is shared with Russia: Kazakhstan yields for the tie-break.
        'RU' => ['Russia', 7],
        'KZ' => ['Kazakistan', 7],
        'LA' => ['Laos', 856],
        'LB' => ['Libano', 961],
        'LC' => ['Santa Lucia', 1758],
        'LI' => ['Liechtenstein', 423],
        'LK' => ['Sri Lanka', 94],
        'LR' => ['Liberia', 231],
        'LS' => ['Lesotho', 266],
        'LT' => ['Lituania', 370],
        'LU' => ['Lussemburgo', 352],
        'LV' => ['Lettonia', 371],
        'LY' => ['Libia', 218],
        'MA' => ['Marocco', 212],
        'MC' => ['Monaco', 377],
        'MD' => ['Moldavia', 373],
        'ME' => ['Montenegro', 382],
        'MG' => ['Madagascar', 261],
        'MH' => ['Isole Marshall', 692],
        'MK' => ['Macedonia del Nord', 389],
        'ML' => ['Mali', 223],
        'MM' => ['Birmania', 95],
        'MN' => ['Mongolia', 976],
        'MO' => ['Macao', 853],
        'MP' => ['Isole Marianne Settentrionali', 1670],
        'MQ' => ['Martinica', 596],
        'MR' => ['Mauritania', 222],
        'MS' => ['Montserrat', 1664],
        'MT' => ['Malta', 356],
        'MU' => ['Mauritius', 230],
        'MV' => ['Maldive', 960],
        'MW' => ['Malawi', 265],
        'MX' => ['Messico', 52],
        'MY' => ['Malaysia', 60],
        'MZ' => ['Mozambico', 258],
        'NA' => ['Namibia', 264],
        'NC' => ['Nuova Caledonia', 687],
        'NE' => ['Niger', 227],
        'NF' => ['Isola Norfolk', 672],
        'NG' => ['Nigeria', 234],
        'NI' => ['Nicaragua', 505],
        'NL' => ['Paesi Bassi', 31],
        'NO' => ['Norvegia', 47],
        'NP' => ['Nepal', 977],
        'NR' => ['Nauru', 674],
        'NU' => ['Niue', 683],
        'NZ' => ['Nuova Zelanda', 64],
        'OM' => ['Oman', 968],
        'PA' => ['Panama', 507],
        'PE' => ['Perù', 51],
        'PF' => ['Polinesia francese', 689],
        'PG' => ['Papua Nuova Guinea', 675],
        'PH' => ['Filippine', 63],
        'PK' => ['Pakistan', 92],
        'PL' => ['Polonia', 48],
        'PM' => ['Saint-Pierre e Miquelon', 508],
        'PR' => ['Portorico', 1787],
        'PS' => ['Palestina', 970],
        'PT' => ['Portogallo', 351],
        'PW' => ['Palau', 680],
        'PY' => ['Paraguay', 595],
        'QA' => ['Qatar', 974],
        'RE' => ['Riunione', 262],
        'RO' => ['Romania', 40],
        'RS' => ['Serbia', 381],
        'RW' => ['Ruanda', 250],
        'SA' => ['Arabia Saudita', 966],
        'SB' => ['Isole Salomone', 677],
        'SC' => ['Seychelles', 248],
        'SD' => ['Sudan', 249],
        'SE' => ['Svezia', 46],
        'SG' => ['Singapore', 65],
        'SH' => ["Sant'Elena", 290],
        'SI' => ['Slovenia', 386],
        'SK' => ['Slovacchia', 421],
        'SL' => ['Sierra Leone', 232],
        'SM' => ['San Marino', 378],
        'SN' => ['Senegal', 221],
        'SO' => ['Somalia', 252],
        'SR' => ['Suriname', 597],
        'SS' => ['Sudan del Sud', 211],
        'ST' => ['São Tomé e Príncipe', 239],
        'SV' => ['El Salvador', 503],
        'SX' => ['Sint Maarten', 1721],
        'SY' => ['Siria', 963],
        'SZ' => ['Eswatini', 268],
        'TC' => ['Isole Turks e Caicos', 1649],
        'TD' => ['Ciad', 235],
        'TG' => ['Togo', 228],
        'TH' => ['Thailandia', 66],
        'TJ' => ['Tagikistan', 992],
        'TL' => ['Timor Est', 670],
        'TM' => ['Turkmenistan', 993],
        'TN' => ['Tunisia', 216],
        'TO' => ['Tonga', 676],
        'TR' => ['Turchia', 90],
        'TT' => ['Trinidad e Tobago', 1868],
        'TW' => ['Taiwan', 886],
        'TZ' => ['Tanzania', 255],
        'UA' => ['Ucraina', 380],
        'UG' => ['Uganda', 256],
        'US' => ['Stati Uniti', 1],
        'CA' => ['Canada', 1],
        'UY' => ['Uruguay', 598],
        'UZ' => ['Uzbekistan', 998],
        'VA' => ['Città del Vaticano', 39],
        'VC' => ['Saint Vincent e Grenadine', 1784],
        'VE' => ['Venezuela', 58],
        'VG' => ['Isole Vergini Britanniche', 1284],
        'VI' => ['Isole Vergini Americane', 1340],
        'VN' => ['Vietnam', 84],
        'VU' => ['Vanuatu', 678],
        'WF' => ['Wallis e Futuna', 681],
        'WS' => ['Samoa', 685],
        'YE' => ['Yemen', 967],
        'YT' => ['Mayotte', 262],
        'ZA' => ['Sudafrica', 27],
        'ZM' => ['Zambia', 260],
        'ZW' => ['Zimbabwe', 263],
    ];

    /** @return array<string, array{0: string, 1: int}> */
    public static function all(): array
    {
        return self::CODES;
    }

    /** The dial code for an ISO country, null when unknown or not a string. */
    public static function dial(mixed $iso): ?int
    {
        return self::CODES[is_string($iso) ? $iso : ''][1] ?? null;
    }

    /**
     * Two Unicode regional indicator symbols for an ISO country code.
     * Only ever called with the keys of {@see CODES}; a malformed input
     * degrades to an empty flag.
     */
    public static function emoji(mixed $iso): string
    {
        if (! is_string($iso) || ! preg_match('/^[A-Z]{2}$/', $iso)) {
            return '';
        }

        return implode('', array_map(
            fn (string $letter): string => mb_chr(0x1F1E6 + ord($letter) - ord('A')),
            mb_str_split($iso),
        ));
    }

    /** @return array<string, string> ISO code => flag + country name + dial code */
    public static function options(): array
    {
        $options = [];

        foreach (self::CODES as $iso => [$name, $dial]) {
            $options[$iso] = self::emoji($iso).' '.$name.' (+'.$dial.')';
        }

        return $options;
    }

    /** The E.164 prefix ("+39") for an ISO country, null when unknown. */
    public static function prefix(?string $iso): ?string
    {
        $dial = self::dial($iso);

        return $dial === null ? null : '+'.$dial;
    }
}
