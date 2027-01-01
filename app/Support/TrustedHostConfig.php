<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final class TrustedHostConfig
{
    /**
     * Parse a raw TRUSTED_HOSTS value into Symfony trusted-host patterns.
     *
     * Every entry is an EXACT hostname, converted to an anchored regex —
     * the ^host$ form is the one Symfony matches with a hash lookup
     * (Request::setTrustedHosts) and the request host never matches a
     * superstring. No wildcards: preg_quote would turn "*.example.com"
     * into a literal that never matches a real host — the operator would
     * silently exclude the subdomains they meant to trust. The boot fails
     * loudly instead. The APP_URL host is trusted implicitly by the vendor
     * default (TrustHosts::at with subdomains=true is NOT used: see the
     * bootstrap comment for the explicit-hosts ruling).
     *
     * @return list<string>
     */
    public static function fromString(string $trustedHosts): array
    {
        $hosts = array_values(array_filter(array_map(
            trim(...),
            explode(',', $trustedHosts),
        )));

        $wildcard = array_filter($hosts, static fn (string $host): bool => str_contains($host, '*'));

        if ($wildcard !== []) {
            throw new RuntimeException(
                'TRUSTED_HOSTS entries must be exact hostnames (no wildcards): '
                .'list the exact domains the app is served on. The host of APP_URL is '
                .'always trusted implicitly by the vendor default, so list only extra domains.',
            );
        }

        return array_map(
            static fn (string $host): string => '^'.preg_quote($host, '/').'$',
            $hosts,
        );
    }
}
