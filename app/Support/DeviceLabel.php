<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Turns a raw user agent into a "Browser · Platform" label for the session
 * hygiene panel (#251): operators recognize "Chrome · macOS", not
 * "Mozilla/5.0 (Macintosh...) AppleWebKit/537.36 ...". Deliberately a light
 * match on the big five browsers and the common platforms — anything else
 * falls back to the raw string (a labeled unknown is an unknown), with no
 * composer dependency. Detection order matters: Edge/Firefox/Opera carry a
 * Chrome substring and iOS Safari carries an OS X substring.
 */
final class DeviceLabel
{
    public static function fromUserAgent(string $userAgent): string
    {
        $browser = self::detectBrowser($userAgent);
        $platform = self::detectPlatform($userAgent);

        if ($browser === null && $platform === null) {
            // Troncato come fa currentDevice() da sempre: un agente
            // riconosciuto è già corto, quello sconosciuto non deve poter
            // degradare la card sessioni o la mail di revoca (#251).
            return $userAgent !== ''
                ? Str::limit($userAgent, 120)
                : 'dispositivo sconosciuto';
        }

        return collect([$browser, $platform])->filter()->implode(' · ');
    }

    private static function detectBrowser(string $userAgent): ?string
    {
        return match (true) {
            // EdgiOS/EdgA prima di Safari/ e Chrome/: gli UA Edge mobile li
            // contengono tutti e due.
            str_contains($userAgent, 'Edg/') || str_contains($userAgent, 'EdgiOS/') || str_contains($userAgent, 'EdgA/') => 'Edge',
            str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'OPR/') || str_contains($userAgent, 'Opera') => 'Opera',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => null,
        };
    }

    private static function detectPlatform(string $userAgent): ?string
    {
        return match (true) {
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') || str_contains($userAgent, 'iPod') => 'iOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') || str_contains($userAgent, 'X11') => 'Linux',
            default => null,
        };
    }
}
