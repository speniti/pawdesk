<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\Tenant;
use App\Models\User;

test('/ redirects to login when unauthenticated', function () {
    $this->get('/')->assertRedirect('/login');
});

test('dashboard responds 200 when authenticated with tenant', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->forTenant($tenant)->create();

    $this->actingAs($user)
        ->withSession([EnforceSessionLifetime::STARTED_AT_KEY => now()->timestamp]);

    $this->get("/$tenant->slug")->assertSuccessful();
});
