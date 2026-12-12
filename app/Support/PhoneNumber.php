<?php

declare(strict_types=1);

namespace App\Support;

class PhoneNumber
{
    /**
     * The user-facing formatting (spaces, parentheses, dashes, dots and a
     * 00 international prefix) is accepted while typing, but storage is
     * always canonical E.164 (#227). Deliberately conservative: separators
     * are stripped and 00 is rewritten as '+', nothing else is inferred —
     * a missing international prefix stays a validation error so a foreign
     * number can never get silently italianized.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // The u flag makes \s cover Unicode whitespace (NBSP and friends
        // come with pastes from address books and dialers).
        $digits = preg_replace('/[\s.\-()]/u', '', $value);

        if ($digits === null) {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = mb_substr($digits, 2);
            $digits = $digits === '' ? null : '+'.$digits;
        }

        return $digits === null || $digits === '' ? null : $digits;
    }
}
