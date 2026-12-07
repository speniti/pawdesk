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
    // e rispettare le dimensioni e il formato dichiarati (32 tab Safari,
    // 180 standard Apple).
    expect(public_path('favicon-32.png'))->toBeFile()
        ->and(public_path('apple-touch-icon.png'))->toBeFile();

    $meta32 = getimagesize(public_path('favicon-32.png'));
    $metaApple = getimagesize(public_path('apple-touch-icon.png'));

    expect($meta32)->toBeArray()
        ->and($metaApple)->toBeArray();

    [$width32, $height32, $type32] = $meta32;
    [$widthApple, $heightApple, $typeApple] = $metaApple;

    expect($width32)->toBe(32)
        ->and($height32)->toBe(32)
        ->and($type32)->toBe(IMAGETYPE_PNG)
        ->and($widthApple)->toBe(180)
        ->and($heightApple)->toBe(180)
        ->and($typeApple)->toBe(IMAGETYPE_PNG);

    // Canarini sui pixel (GD: alpha 127 = trasparente, 0 = opaco), su tutti
    // e 4 gli angoli: qlmanage compone su bianco e flatta l'alpha, quindi
    // favicon-32 deve essere trasparente agli angoli (nessun quadrato nelle
    // tab Safari dark mode, review #195 I-1); iOS composita su nero le aree
    // trasparenti, quindi apple-touch è opaco sul grigio-950 della ruling.
    $image32 = imagecreatefrompng(public_path('favicon-32.png'));
    $imageApple = imagecreatefrompng(public_path('apple-touch-icon.png'));

    $transparentCorners = 0;
    foreach ([[0, 0], [31, 0], [0, 31], [31, 31]] as [$x, $y]) {
        $transparentCorners += (int) (imagecolorsforindex($image32, imagecolorat($image32, $x, $y))['alpha'] === 127);
    }

    $gray950Corners = 0;
    foreach ([[0, 0], [179, 0], [0, 179], [179, 179]] as [$x, $y]) {
        $corner = imagecolorsforindex($imageApple, imagecolorat($imageApple, $x, $y));
        $gray950Corners += (int) ($corner['alpha'] === 0 && [$corner['red'], $corner['green'], $corner['blue']] === [3, 7, 18]);
    }

    // La rigenerazione non deve produrre un canvas vuoto: almeno un pixel
    // amber (almeno metà opaco) in ciascun asset.
    $containsAmber = function ($image, int $size): bool {
        for ($x = 0; $x < $size; $x++) {
            for ($y = 0; $y < $size; $y++) {
                $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                if ($pixel['alpha'] < 64 && $pixel['red'] >= 200 && $pixel['green'] >= 100 && $pixel['blue'] <= 80) {
                    return true;
                }
            }
        }

        return false;
    };

    expect($transparentCorners)->toBe(4)
        ->and($gray950Corners)->toBe(4)
        ->and($containsAmber($image32, 32))->toBeTrue()
        ->and($containsAmber($imageApple, 180))->toBeTrue();
});
