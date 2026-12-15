<?php

declare(strict_types=1);

use App\Support\DeviceLabel;

test('it names the browser and the platform', function () {
    expect(DeviceLabel::fromUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'))
        ->toBe('Chrome · macOS')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36 Edg/121.0.0.0'))
        ->toBe('Edge · Windows')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1'))
        ->toBe('Safari · iOS')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (X11; Linux x86_64; rv:122.0) Gecko/20100101 Firefox/122.0'))
        ->toBe('Firefox · Linux');
});

test('it falls back to the raw agent when nothing matches', function () {
    expect(DeviceLabel::fromUserAgent('curl/8.4.0'))->toBe('curl/8.4.0')
        ->and(DeviceLabel::fromUserAgent(''))->toBe('dispositivo sconosciuto');
});

test('it keeps the order-sensitive arms on their toes', function () {
    expect(DeviceLabel::fromUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 OPR/105.0.0.0'))
        ->toBe('Opera · macOS')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1'))
        ->toBe('Chrome · iOS')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/121.0 Mobile/15E148 Safari/605.1.15'))
        ->toBe('Firefox · iOS')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'))
        ->toBe('Chrome · Android')
        ->and(DeviceLabel::fromUserAgent('Mozilla/5.0 (Android 14; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) EdgA/120.0.0.0 Chrome/120.0.0.0 Mobile Safari/537.36'))
        ->toBe('Edge · Android');
});

test('it truncates an unrecognized agent to the label bound', function () {
    $raw = str_repeat('MysteryBot/', 40);

    $label = DeviceLabel::fromUserAgent($raw);

    // Il bound di Str::limit è 120 caratteri PIÙ l'ellissi: oltre quello
    // la label sconosciuta non deve mai crescere.
    expect(mb_strlen($label))->toBeLessThanOrEqual(123)
        ->and($label)->toStartWith('MysteryBot/')
        ->and($label)->toEndWith('...');
});
