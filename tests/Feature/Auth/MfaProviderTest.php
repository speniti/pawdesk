<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

test('the panel uses the pawdesk app authentication provider', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;

    assert($provider instanceof PawDeskAppAuthentication);

    expect($provider)->toBeInstanceOf(PawDeskAppAuthentication::class) // @phpstan-ignore pest.expectation.redundant (guard runtime voluto: assert() copre solo il narrowing statico, #76)
        ->and($provider->isRecoverable())->toBeTrue()
        ->and($provider->getBrandName())->toBe('PawDesk');
});

test('the profile page renders with the mfa management section', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    Livewire::test(Profile::class)->assertSuccessful();
});

test('no mfa action schema contains a password field', function () {
    $tenant = Tenant::factory()->create();
    $mfaUser = User::factory()->admin()->forTenant($tenant)->withMfa()->create();
    $plainUser = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($mfaUser);
    bootFilamentPanel($tenant);

    $provider = Filament::getMultiFactorAuthenticationProviders()['app'];

    assert($provider instanceof PawDeskAppAuthentication);

    $actions = $provider->getActions();

    expect($actions)->toHaveCount(3);

    // getSchemaComponents() non è disponibile su Action in Filament 5.12:
    // il pin usa l'escape previsto dal brief — i nomi dei campi dello schema
    // del modal, letti dal componente Livewire dopo il mount in-memory (#76).
    // Il SetUp è nascosto per un utente con MFA attiva (e Regenerate/Disable
    // per uno senza): ogni action è montata con lo stato utente che la rende
    // visibile, su un componente dedicato per evitare stacking dei mount.
    $componentForRegenerate = Livewire::test(Profile::class)->instance();

    assert($componentForRegenerate instanceof Profile);

    $componentForRegenerate->mountAction('regenerateAppAuthenticationRecoveryCodes', [], ['schemaComponent' => 'content']);

    $componentForDisable = Livewire::test(Profile::class)->instance();

    assert($componentForDisable instanceof Profile);

    $componentForDisable->mountAction('disableAppAuthentication', [], ['schemaComponent' => 'content']);

    actingAs($plainUser);

    $componentForSetUp = Livewire::test(Profile::class)->instance();

    assert($componentForSetUp instanceof Profile);

    $componentForSetUp->mountAction('setUpAppAuthentication', [], ['schemaComponent' => 'content']);

    actingAs($mfaUser);

    $mountedSchemaNames = [
        0 => ['setUpAppAuthentication', $componentForSetUp],
        1 => ['regenerateAppAuthenticationRecoveryCodes', $componentForRegenerate],
        2 => ['disableAppAuthentication', $componentForDisable],
    ];

    foreach ($mountedSchemaNames as $index => [$actionName, $component]) {
        // Gli elementi di getActions() e i valori di getFlatFields() sono già
        // tipizzati dai PHPDoc vendor (array<Action> / whereInstanceOf(Field)):
        // nessuna assert di narrowing serve qui.
        $action = $actions[$index];

        // L'ordine del provider è SetUp, Regenerate, Disable: il nome verificato
        // qui lega il pin all'action giusta anche se l'ordine cambiasse.
        expect($action->getName())->toBe($actionName)
            ->and($action->getLabel())->toBeString();

        $mountedSchema = $component->getSchema('mountedActionSchema0');

        assert($mountedSchema instanceof Schema);

        $fieldNames = [];

        foreach ($mountedSchema->getFlatFields(withHidden: true) as $field) {
            $fieldNames[] = $field->getName();
        }

        expect($fieldNames)->not->toContain('password');
    }
});
