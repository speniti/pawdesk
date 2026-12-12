<?php

declare(strict_types=1);

use App\Support\PhoneNumber;

test('the national number is composed with the selected country dial code', function () {
    expect(PhoneNumber::compose('IT', '333 123 4567'))->toBe('+393331234567')
        ->and(PhoneNumber::compose('DE', '3012345678'))->toBe('+493012345678');
});

test('composition is digits-faithful: no trunk digit is stripped', function () {
    // Per-country trunk rules (IT keeps the urban 0, DE drops it) are
    // semantic phone knowledge that stays out of scope (#230): the number
    // is stored exactly as the operator typed it after the prefix.
    expect(PhoneNumber::compose('IT', '06 12345678'))->toBe('+390612345678')
        ->and(PhoneNumber::compose('DE', '030 12345678'))->toBe('+4903012345678');
});

test('a leading 00 is rewritten as an international + prefix', function () {
    expect(PhoneNumber::compose('IT', '0039 333 123 4567'))->toBe('+393331234567');
});

test('a full international paste is preserved as typed', function () {
    expect(PhoneNumber::compose('IT', '+39 333 123 4567'))->toBe('+393331234567')
        ->and(PhoneNumber::compose(null, '+44 20 1234 5678'))->toBe('+442012345678');
});

test('composition fails closed without a country', function () {
    expect(PhoneNumber::compose(null, '333 123 4567'))->toBeNull();
});

test('letters in the national number fail composition', function () {
    expect(PhoneNumber::compose('IT', 'abc 123'))->toBeNull();
});

test('a too-short national number fails composition', function () {
    expect(PhoneNumber::compose('IT', '12345'))->toBeNull();
});

test('null input composes to null', function () {
    expect(PhoneNumber::compose('IT', null))->toBeNull();
});

test('a known prefix is split back into country and national number', function () {
    expect(PhoneNumber::split('+393331234567'))->toBe(['IT', '3331234567'])
        ->and(PhoneNumber::split('+493012345678'))->toBe(['DE', '3012345678']);
});

test('the shared dial code 1 resolves to a NANP country', function () {
    [$country, $national] = PhoneNumber::split('+15551234567');

    expect($country)->toBe('US')
        ->and($national)->toBe('5551234567');
});

test('an unknown prefix stays intact with an empty country', function () {
    expect(PhoneNumber::split('+8991234567'))->toBe([null, '+8991234567']);
});

test('a null phone falls back to the italian default with an empty national number', function () {
    expect(PhoneNumber::split(null))->toBe(['IT', null]);
});
