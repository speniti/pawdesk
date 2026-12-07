<?php

declare(strict_types=1);

use App\Models\User;

use function Pest\Laravel\get;

test('the panel layout declares the brand favicon', function () {
    // Senza un Admin la login redirige alla registrazione (Login.php mount)
    User::factory()->admin()->create();

    get('/login')
        ->assertOk()
        ->assertSee(
            '<link rel="icon" href="'.asset('favicon.svg').'" />',
            false,
        );
});
