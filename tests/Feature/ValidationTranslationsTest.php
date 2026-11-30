<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;

test('native validation rules resolve to italian messages instead of raw keys', function () {
    // Con APP_LOCALE=it, senza lang/it/validation.php i messaggi nativi
    // Laravel si risolvono nella CHIAVE LETTERALE ("validation.required"):
    // una submit vuota della challenge MFA mostrava proprio quella stringa
    // accanto al campo (review laravel-specialist 30/11/2026, #76).
    expect(app()->getLocale())->toBe('it');

    $messages = Validator::make([], [
        'email' => 'required|email',
        'codice' => 'required|max:6',
    ])->errors()->all();

    expect($messages)->not->toBeEmpty()
        ->and(collect($messages)->every(
            fn (string $message): bool => $message !== '' && ! str_starts_with($message, 'validation.'),
        ))->toBeTrue();
});
