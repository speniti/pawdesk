<?php

declare(strict_types=1);

use App\Support\DialCodes;

test('the dial codes list is well formed', function () {
    foreach (DialCodes::all() as $iso => [$name, $dial]) {
        expect($iso)
            ->toMatch('/^[A-Z]{2}$/')
            ->and($name)->not->toBe('')
            ->and($dial)->toBeInt()
            ->and($dial)->toBeGreaterThan(0)
            ->and($dial)->toBeLessThan(10000);
    }
});

test('italy is in the list with its dial code', function () {
    expect(DialCodes::all()['IT'])->toBe(['Italia', 39]);
});

test('each dial code maps to a country flag emoji', function () {
    $emoji = DialCodes::emoji('IT');

    expect(mb_strlen($emoji))->toBe(2)
        ->and($emoji)->toBe('🇮🇹');
});

test('the select options carry the flag, the country name and the dial code', function () {
    $options = DialCodes::options();

    expect($options)->toHaveKey('IT')
        ->and($options['IT'])->toBe('🇮🇹 Italia (+39)');
});
