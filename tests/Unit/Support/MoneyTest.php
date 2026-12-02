<?php

declare(strict_types=1);

use App\Support\Money;

test('formats integer cents as Italian EUR currency', function (int $cents, string $expected) {
    expect(Money::formatCents($cents))->toBe($expected);
})->with([
    'zero' => [0, "0,00\u{00A0}€"],
    'whole euros' => [5000, "50,00\u{00A0}€"],
    'fractional cents' => [2894, "28,94\u{00A0}€"],
    'thousands' => [123456, "1.234,56\u{00A0}€"],
    'negative' => [-150, "-1,50\u{00A0}€"],
]);
