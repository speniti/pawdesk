<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final class TrustedHostConfig
{
    /**
     * The patterns the middleware must enforce: the declared hosts plus the
     * host of APP_URL (the canonical domain every generated URL points to
     * once the root is pinned, #197).
     *
     * Auto-appending the canonical host makes the original self-lockout
     * class impossible: an operator listing only extra domains cannot 400
     * the main domain by following the guidance. An empty TRUSTED_HOSTS
     * keeps the feature off — no implicit patterns (dev/CI unchanged, same
     * semantics as an empty TRUSTED_PROXIES).
     *
     * @return list<string>
     */
    public static function forServedHosts(string $trustedHosts, string $applicationUrl): array
    {
        $patterns = self::fromString($trustedHosts);

        if ($patterns === []) {
            return [];
        }

        $applicationHost = parse_url($applicationUrl, PHP_URL_HOST);

        if (is_string($applicationHost) && $applicationHost !== '') {
            $anchored = '^'.preg_quote($applicationHost, '/').'$';

            if (! in_array($anchored, $patterns, true)) {
                $patterns[] = $anchored;
            }
        }

        return $patterns;
    }

    /**
     * Parse a raw TRUSTED_HOSTS value into Symfony trusted-host patterns.
     *
     * Every entry is an EXACT hostname validated against a strict grammar
     * (letters, digits, dots, hyphens; no wildcards, ports or schemes) and
     * converted to an anchored regex — the ^host$ form is the one Symfony
     * matches with a hash lookup (Request::setTrustedHosts) and the request
     * host never matches a superstring. Anything the grammar rejects would
     * be preg_quoted into a literal that never matches a real host: the
     * operator would silently exclude domains they meant to trust, so the
     * boot fails loudly instead (same philosophy as TrustedProxyConfig).
     *
     * @return list<string>
     */
    public static function fromString(string $trustedHosts): array
    {
        $hosts = array_values(array_filter(array_map(
            trim(...),
            explode(',', $trustedHosts),
        )));

        $implausible = array_filter(
            $hosts,
            static fn (string $host): bool => preg_match('/^(?!-)[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/i', $host) !== 1,
        );

        if ($implausible !== []) {
            throw new RuntimeException(
                'TRUSTED_HOSTS entries must be plausible hostnames (letters, digits, dots '
                .'and hyphens only — no wildcards, ports or schemes): an entry that preg_quote '
                .'escapes would silently match nothing and domains meant to be trusted would '
                .'be rejected. The host of APP_URL is added automatically when TRUSTED_HOSTS '
                .'is set: list only extra domains (plus localhost for the compose healthcheck).',
            );
        }

        return array_map(
            static fn (string $host): string => '^'.preg_quote($host, '/').'$',
            $hosts,
        );
    }
}
