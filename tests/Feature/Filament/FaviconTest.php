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
