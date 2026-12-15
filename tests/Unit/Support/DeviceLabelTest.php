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
