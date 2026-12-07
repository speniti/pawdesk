<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\get;

test('the panel layout declares the brand favicon', function () {
    // Senza un Admin la login redirige alla registrazione (Login.php mount)
    User::factory()->admin()->create();

    // Il pin byte-exact del markup è intenzionale: oltre al wiring
    // config→layout fa da canarino se un upgrade Filament cambia la
    // serializzazione del tag.
    get('/login')
        ->assertOk()
        ->assertSee(
            '<link rel="icon" href="'.asset('favicon.svg').'" />',
            false,
        );

    // Il link resta renderizzato anche se l'asset sparisce da public/:
    // l'assert sul filesystem chiude quel buco (in contesto test i file
    // statici non passano dall'app, quindi niente asserzione HTTP).
    expect(File::exists(public_path('favicon.svg')))->toBeTrue();
});

test('safari and ios get png fallback favicons', function () {
    User::factory()->admin()->create();

    get('/login')
        ->assertOk()
        ->assertSee(
            '<link rel="alternate icon" type="image/png" sizes="32x32" href="'.asset('favicon-32.png').'" />',
            false,
        )
        ->assertSee(
            '<link rel="apple-touch-icon" href="'.asset('apple-touch-icon.png').'" />',
            false,
        );

    // Stessa disciplina del test dell'SVG: i PNG devono esistere in public/
    // con le dimensioni dichiarate (32 tab Safari, 180 standard Apple).
    expect(File::exists(public_path('favicon-32.png')))->toBeTrue()
        ->and(File::exists(public_path('apple-touch-icon.png')))->toBeTrue();

    [$width32, $height32] = getimagesize(public_path('favicon-32.png'));
    [$widthApple, $heightApple] = getimagesize(public_path('apple-touch-icon.png'));

    expect($width32)->toBe(32)
        ->and($height32)->toBe(32)
        ->and($widthApple)->toBe(180)
        ->and($heightApple)->toBe(180);
});
