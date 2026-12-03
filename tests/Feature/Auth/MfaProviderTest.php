<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

function pawDeskMfaProvider(): PawDeskAppAuthentication
{
    // Recupero per instanceof e non per la chiave 'app' dell'array
    // (review test-automator 03/12/2026, m2): robusto a cambi dell'id
    // interno del provider vendor e a pannelli con più provider.
    $provider = collect(Filament::getMultiFactorAuthenticationProviders())
        ->first(fn (MultiFactorAuthenticationProvider $candidate): bool => $candidate instanceof PawDeskAppAuthentication);

    assert($provider instanceof PawDeskAppAuthentication);

    return $provider;
}

test('the panel uses the pawdesk app authentication provider', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    $provider = pawDeskMfaProvider();

    expect($provider)->toBeInstanceOf(PawDeskAppAuthentication::class) // @phpstan-ignore pest.expectation.redundant (guard runtime voluto: assert() copre solo il narrowing statico, #76)
        ->and($provider->isRecoverable())->toBeTrue()
        ->and($provider->getBrandName())->toBe('PawDesk');
});

test('the totp verification window is tightened to one timestep', function () {
    // Pin anti-drift della review security-engineer (03/12/2026, #159 M1):
    // la finestra vendor ±8 accetta 17 timestep validi e lascia ~31% di
    // margine di brute force a una sessione MFA rubata (5 tentativi/min,
    // tetto assoluto 72h). ±1 = 3 timestep, tolleranza di clock ±30s,
    // margine ~6%: la stessa istanza copre challenge di login e action MFA.
    $tenant = Tenant::factory()->create();
    $user = User::factory()->admin()->forTenant($tenant)->create();

    actingAs($user);
    bootFilamentPanel($tenant);

    expect(pawDeskMfaProvider()->getCodeWindow())->toBe(1);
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
        // Gli elementi di getActions() sono tipizzati dai PHPDoc vendor
        // (array<Action>): nessuna assert di narrowing serve qui.
        $action = $actions[$index];

        // L'ordine del provider è SetUp, Regenerate, Disable e il pairing è
        // POSIZIONALE ($actions[$index] contro l'action montata al medesimo
        // indice): un cambio d'ordine in getActions() rompe il pin — voluto,
        // la UI di management renderizza in quest'ordine (correzione
        // review test-automator 30/11/2026, #76).
        expect($action->getName())->toBe($actionName);

        expect(mfaFieldNamesRecursively($component, 0))->not->toContain('password');
    }

    // Regenerate, profondità successiva: il flusso REALE (callMountedAction)
    // monta la modal action showNewRecoveryCodes al nesting index 1, con i
    // suoi link copia/scarica: anche i suoi campi annidati finiscono nel pin
    // anti-password (#9, #76).
    actingAs($mfaUser);

    mfaSetRegenerateCode($componentForRegenerate, $provider->getCurrentCode($mfaUser));
    $componentForRegenerate->callMountedAction();

    expect($componentForRegenerate->getMountedAction(1)?->getName())->toBe('showNewRecoveryCodes')
        ->and(mfaFieldNamesRecursively($componentForRegenerate, 1))->not->toContain('password');
});

/**
 * Nomi dei campi a qualsiasi profondità dell'action montata al nesting
 * index dato: schema del modal (getFlatFields) più gli schemi delle modal
 * actions montate (getModalActions/getNestingIndex), ricorsivamente.
 * Una struttura non montata o senza campi contribuisce con una lista vuota:
 * l'assenza stessa è l'asserzione anti-password valida (#9, #76).
 *
 * @return array<string>
 */
function mfaFieldNamesRecursively(Profile $component, int $nestingIndex): array
{
    $schema = $component->getSchema("mountedActionSchema{$nestingIndex}");

    assert($schema instanceof Schema);

    $fieldNames = [];

    foreach ($schema->getFlatFields(withHidden: true) as $field) {
        $fieldNames[] = $field->getName();
    }

    $mountedAction = $component->getMountedAction($nestingIndex);

    assert($mountedAction instanceof Action);

    foreach ($mountedAction->getModalActions() as $modalAction) {
        // Solo una modal action effettivamente montata espone uno schema
        // (al proprio nesting index): per le altre l'assenza di campi è
        // l'asserzione valida.
        $modalNestingIndex = $modalAction->getNestingIndex();

        if ($modalNestingIndex === null) {
            continue;
        }

        foreach (mfaFieldNamesRecursively($component, $modalNestingIndex) as $fieldName) {
            $fieldNames[] = $fieldName;
        }
    }

    return $fieldNames;
}
