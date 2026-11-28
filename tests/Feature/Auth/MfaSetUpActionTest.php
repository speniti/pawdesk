<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use PragmaRX\Google2FAQRCode\Google2FA as Google2FAQRCode;

use function Pest\Laravel\actingAs;

const MFA_TEST_SECRET = 'MFRGGZDFMZTWQ2LK';

beforeEach(function () {
    // Secret di setup deterministico: il mount genera il secret dentro gli
    // argomenti cifrati dell'action, quindi lo stub di generateSecretKey dà
    // ai test un valore noto mentre la matematica TOTP (getCurrentOtp,
    // verifyKey, verifyKeyNewer) resta Google2FA reale. Nota: il costruttore
    // del provider vendor typehint la sottoclasse Google2FAQRCode (serve
    // getQRCodeInline), quindi il binding nel container deve usare quella
    // FQCN, non la classe base. Il costruttore imposta il servizio QR via
    // chiamate $this-> interne: bypassato dal partial mock, quindi anche
    // getQRCodeInline va stubbato (il contenuto del QR non è oggetto di test).
    $google2fa = Mockery::mock(Google2FAQRCode::class)->makePartial();
    $google2fa->shouldReceive('generateSecretKey')->andReturn(MFA_TEST_SECRET);
    $google2fa->shouldReceive('getQRCodeInline')->andReturn('data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciLz4=');
    $this->app->instance(Google2FAQRCode::class, $google2fa);

    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    // Il pannello (e con esso il provider MFA) viene costruito durante il
    // boot dell'applicazione, prima dei beforeEach del test: a quell'atto il
    // binding del mock non esiste ancora e il provider finirebbe con un
    // Google2FA reale (secret random). Qui lo si registra di nuovo via API
    // pubblica del pannello, così `make()` risolve il mock dal container (#76).
    Filament::getDefaultPanel()->multiFactorAuthentication(
        PawDeskAppAuthentication::make()->recoverable()->brandName('PawDesk'),
        isRequired: false,
    );
});

/**
 * Le action MFA vivono nel componente schema della pagina di profilo
 * (EditProfile::content → sezione multi-factor). Il mount via request
 * Livewire (Testable::mountAction/callAction) non risolve silenziosamente
 * le action dentro i componenti schema delle pagine in Filament 5.12
 * (resolveSchemaComponentAction dentro la request non trova la action),
 * mentre la stessa risoluzione in-memory sul componente renderizzato
 * funziona: i test pilotano il ciclo di vita dell'action direttamente
 * sull'istanza Livewire.
 */
function mfaMountSetUpAction(Profile $component): void
{
    $component->mountAction('setUpAppAuthentication', [], ['schemaComponent' => 'content']);
}

function mfaSetCode(Profile $component, string $code): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['code'] = $code;
    $component->mountedActions = $mountedActions;
}

test('an admin without mfa can open the setup action and see the qr code', function () {
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountSetUpAction($component);

    $mountedSchema = $component->getSchema('mountedActionSchema0');

    assert($mountedSchema instanceof Schema);

    // Il modal è il wizard dell'action: il testo italiano e il secret montato
    // (che arriva dal decrypt degli argomenti cifrati al mount) devono
    // comparire nel rendering dello schema.
    expect($mountedSchema->toHtml())
        ->toContain('Scansiona il QR code')
        ->toContain('In alternativa, inserisci manualmente questa chiave:')
        ->toContain(MFA_TEST_SECRET);
});

test('an admin can enable mfa with a valid code', function () {
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountSetUpAction($component);

    $code = (new Google2FA)->getCurrentOtp(MFA_TEST_SECRET);

    mfaSetCode($component, $code);

    $component->callMountedAction();

    $fresh = $this->admin->fresh();

    assert($fresh instanceof User);

    expect($fresh->app_authentication_secret)->toBe(MFA_TEST_SECRET)
        ->and($fresh->app_authentication_recovery_codes)->toBeArray()->toHaveCount(8);
});

test('setup is rejected with an invalid code', function () {
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountSetUpAction($component);

    mfaSetCode($component, '000000');

    $thrown = null;

    try {
        $component->callMountedAction();
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('mountedActions.0.data.code')
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])->toContain('Il codice non è valido. Controlla l\'orario del dispositivo e riprova.');

    expect($this->admin->fresh()->app_authentication_secret)->toBeNull();
});
