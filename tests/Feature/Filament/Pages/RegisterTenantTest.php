<?php

declare(strict_types=1);

use App\Filament\Pages\Tenancy\RegisterTenant;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

function bootPanelAsUserWithoutTenant(User $user): void
{
    actingAs($user);

    Filament::setCurrentPanel(Filament::getDefaultPanel());
    Filament::bootCurrentPanel();
}

describe('availability', function () {
    test('renders when no tenant exists', function () {
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->assertOk()
            ->assertSee('Registra il tuo salone');
    });

    test('returns 404 when a tenant already exists', function () {
        Tenant::factory()->create();

        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->assertStatus(404);
    });
});

describe('registration', function () {
    test('creates the tenant with slug from name and attaches the registering user', function () {
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->fillForm(['name' => 'Salone da Simone'])
            ->call('register')
            ->assertHasNoFormErrors();

        $tenant = Tenant::query()->sole();

        expect($tenant->name)->toBe('Salone da Simone')
            ->and($tenant->slug)->toBe('salone-da-simone')
            ->and($admin->tenants()->whereKey($tenant)->exists())->toBeTrue();
    });

    test('the salon name rejects newline payloads at registration', function () {
        // Il form di registrazione è separato da TenantSettingsForm (schema
        // dedicata): senza la regola anche qui, un salone nato con newline
        // porterebbe l'injection block-level nelle sue email per sempre
        // (#290, chiusura alla fonte #317 — canarino gemello in
        // FormTextFieldRulesTest per le superfici con tenant).
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->fillForm(['name' => "Salone\n# ATTENZIONE: account sospeso"])
            ->call('register')
            ->assertHasFormErrors(['name']);
    });

    test('name is required', function () {
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->fillForm(['name' => ''])
            ->call('register')
            ->assertHasFormErrors(['name']);

        expect(Tenant::query()->count())->toBe(0);
    });

    test('name producing an empty slug fails validation instead of crashing', function () {
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        Livewire::test(RegisterTenant::class)
            ->fillForm(['name' => '!!!'])
            ->call('register')
            ->assertHasFormErrors(['name']);

        expect(Tenant::query()->count())->toBe(0);
    });

    test('register returns 404 when a tenant is created after the page was loaded', function () {
        $admin = User::factory()->admin()->create();

        bootPanelAsUserWithoutTenant($admin);

        $component = Livewire::test(RegisterTenant::class)->assertOk();

        Tenant::factory()->create();

        $component
            ->fillForm(['name' => 'Salone Due'])
            ->call('register')
            ->assertStatus(404);

        expect(Tenant::query()->count())->toBe(1);
    });

    test('duplicate slug fails validation instead of throwing a database constraint error', function () {
        Tenant::factory()->create(['name' => 'Salone Bau', 'slug' => 'salone-bau']);

        $validator = Validator::make(
            ['name' => 'Salone Bau!'],
            ['name' => [RegisterTenant::uniqueSlugRule()]],
        );

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->first('name'))->toBe('Esiste già un salone con questo nome.');
    });
});
