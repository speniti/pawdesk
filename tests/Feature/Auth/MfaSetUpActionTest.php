<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Filament\Pages\Dashboard;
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

    // Postcondizione spec §6.1: il banner di iscrizione non compare più per
    // l'admin appena iscritto (attivazione + boot del pannello già nel
    // beforeEach; qui si verifica l'assenza del banner dopo il setup) (#25, #76).
    Livewire::test(Dashboard::class)
        ->assertSuccessful()
        ->assertDontSee("Attiva l'autenticazione a due fattori");
});

test('the setup code survives the wizard double validation without replay prevention', function () {
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);

    // Il wizard di Filament valida il passo QR quando si passa al passo
    // successivo e poi rivalida tutti i passi al submit finale: la stessa
    // verifica gira DUE volte. L'anti-replay resta vivo dove il secret è
    // salvato (challenge, disattivazione, rigenerazione — form singoli),
    // ma durante il setup non c'è ancora nessun secret salvato da proteggere:
    // il codice è solo prova di possesso pre-salvataggio (#76). Simuliamo la
    // prima passata consumando il timestep: il submit finale deve riuscire
    // comunque.
    $code = (new Google2FA)->getCurrentOtp(MFA_TEST_SECRET);

    PawDeskAppAuthentication::make()->verifyCode($code, MFA_TEST_SECRET, shouldPreventCodeReuse: true);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountSetUpAction($component);

    mfaSetCode($component, $code);

    $component->callMountedAction();

    expect($this->admin->fresh()->app_authentication_secret)->toBe(MFA_TEST_SECRET);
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
        ->and($thrown?->errors()['mountedActions.0.data.code'] ?? [])->toContain('Il codice non è valido. Riprova.');

    expect($this->admin->fresh()->app_authentication_secret)->toBeNull();
});

test('setup arguments cannot be replayed by a different account', function () {
    // Gli argomenti cifrati del setup (secret + recovery codes + userKey)
    // non possono passare tra account: montati da un admin, devono essere
    // inutilizzabili da un altro utente autenticato. È l'unico ramo di
    // ownership dell'unico flusso che trasporta secret in argomenti — senza
    // pin, un refactor che rompa il check passerebbe verde con un enroll
    // sull'account sbagliato (review test-automator 30/11/2026, #76).
    actingAs($this->admin);
    bootFilamentPanel($this->tenant);

    $component = Livewire::test(Profile::class)->instance();

    assert($component instanceof Profile);

    mfaMountSetUpAction($component);

    // Secondo utente SENZA MFA: l'action closure legge Filament::auth()->user()
    // al momento della CALL, quindi la guard userKey deve rifiutare l'execute.
    $other = User::factory()->admin()->forTenant($this->tenant)->create();

    actingAs($other);

    mfaSetCode($component, (new Google2FA)->getCurrentOtp(MFA_TEST_SECRET));

    $component->callMountedAction();

    expect($other->fresh()->app_authentication_secret)->toBeNull()
        ->and($other->fresh()->app_authentication_recovery_codes)->toBeNull()
        ->and($this->admin->fresh()->app_authentication_secret)->toBeNull()
        ->and($this->admin->fresh()->app_authentication_recovery_codes)->toBeNull();
});
