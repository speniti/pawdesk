<?php

declare(strict_types=1);

namespace App\Support;

class PhoneNumber
{
    /**
     * Composes the canonical E.164 number from the selected country and the
     * operator's input (#230). Deliberately conservative: a full
     * international paste (leading `+`) and the ITU `00` form keep their own
     * prefix, while a bare national number is composed with the selected
     * country's dial code and nothing else is ever inferred — a foreign
     * number can never get silently italianized.
     */
    public static function compose(mixed $country, mixed $value): ?string
    {
        $digits = self::strip($value);

        if ($digits === null) {
            return null;
        }

        if (str_starts_with($digits, '+')) {
            return $digits;
        }

        if (str_starts_with($digits, '00')) {
            return mb_substr($digits, 2) === '' ? null : '+'.mb_substr($digits, 2);
        }

        if (! preg_match('/^\d{6,15}$/', $digits)) {
            return null;
        }

        $dial = DialCodes::dial($country);

        return $dial === null ? null : '+'.$dial.$digits;
    }

    /**
     * Splits a stored E.164 number into selector country and national field
     * for the edit form (#230). The longest matching dial code wins, and an
     * unknown prefix keeps the raw number intact with an empty selector so
     * no wrong prefix is ever shown.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function split(mixed $e164): array
    {
        if ($e164 === null) {
            // The form default: the Italian selector stays visible.
            return ['IT', null];
        }

        if (! is_string($e164)) {
            // Crafted Livewire payloads can carry arrays where a string is
            // expected: fail closed to an empty pair, never a TypeError.
            return [null, null];
        }

        if ($e164 === '') {
            // The form default: the Italian selector stays visible.
            return ['IT', null];
        }

        if (! str_starts_with($e164, '+')) {
            // Non-canonical data: the Italian default composes it on save.
            return ['IT', $e164];
        }

        $bestIso = null;
        $bestLength = 0;

        foreach (DialCodes::all() as $iso => [, $dial]) {
            $prefixLength = 1 + mb_strlen((string) $dial);

            if (str_starts_with($e164, '+'.$dial) && $prefixLength > $bestLength) {
                $bestIso = $iso;
                $bestLength = $prefixLength;
            }
        }

        if ($bestIso === null || mb_strlen($e164) <= $bestLength) {
            return [null, $e164];
        }

        return [$bestIso, mb_substr($e164, $bestLength)];
    }

    /**
     * Strips the separators a caller ID may carry (spaces — including the
     * Unicode variants that come with address-book pastes — parentheses,
     * dashes and dots). No prefix inference happens here.
     */
    public static function strip(mixed $value): ?string
    {
        if (! is_string($value)) {
            // Crafted Livewire payloads can carry arrays where a string is
            // expected: fail closed to null instead of a TypeError.
            return null;
        }

        // The u flag makes \s cover Unicode whitespace (NBSP and friends
        // come with pastes from address books and dialers).
        $digits = preg_replace('/[\s.\-()]/u', '', $value);

        return $digits === null || $digits === '' ? null : $digits;
    }
}
