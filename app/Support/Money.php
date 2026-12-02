<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Number;

final class Money
{
    public static function formatCents(int $cents): string
    {
        return (string) Number::currency($cents / 100, in: 'EUR', locale: 'it');
    }
}
