<?php

declare(strict_types=1);

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\Profile;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MagicLinkService;
use App\Support\SessionRevocation;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

use function Pest\Laravel\actingAs;

pest()->extend(TestCase::class)->use(LazilyRefreshDatabase::class)->in('Feature');

function bootFilamentPanel(Tenant $tenant, Panel|string|null $panel = null): void
{
    Filament::setCurrentPanel($panel ?? Filament::getDefaultPanel());
    Filament::setTenant($tenant);

    Filament::bootCurrentPanel();
}

function bootFilamentPanelAs(User $user, Tenant $tenant, Panel|string|null $panel = null): void
{
    actingAs($user);

    bootFilamentPanel($tenant, $panel);
}

/**
 * #332: simula l'utente "può creare clienti/pet ma non appuntamenti"
 * (servirebbe un terzo ruolo in UserRole): il Gate::before nega SOLO la
 * ability 'create' quando il primo argomento Gate è la stringa
 * Appointment::class — il check corretto (pinato) passa la classe;
 * quello sbagliato un'istanza del record prependata dal vendor
 * (CanBeAuthorized::parseAuthorizationArguments, array_unshift).
 */
function denyAppointmentCreateGate(): void
{
    Gate::before(function (User $user, string $ability, array $arguments) {
        if ($ability === 'create' && ($arguments[0] ?? null) === Appointment::class) {
            return false;
        }

        return null;
    });
}

/**
 * Il Disable usa il secret GIÀ SALVATO dell'utente (nessun secret volatile
 * montato negli argomenti come nella action di attivazione): la matematica
 * TOTP resta quella reale di Google2FA, nessuno stub serve (#76).
 *
 * @return array{provider: PawDeskAppAuthentication, codes: array<string>}
 */
function mfaCodesFor(User $user): array
{
    $provider = PawDeskAppAuthentication::make();

    $provider->saveSecret($user, $provider->generateSecret());

    $codes = $provider->generateRecoveryCodes();
    $provider->saveRecoveryCodes($user, $codes);

    return ['provider' => $provider, 'codes' => $codes];
}

/**
 * @return array{user: User, provider: PawDeskAppAuthentication, codes: array<string>}
 */
function challengeUser(array $attributes = []): array
{
    $provider = PawDeskAppAuthentication::make();
    $user = User::factory()->create($attributes);

    $provider->saveSecret($user, $provider->generateSecret());

    $codes = $provider->generateRecoveryCodes();
    $provider->saveRecoveryCodes($user, $codes);

    return ['user' => $user, 'provider' => $provider, 'codes' => $codes];
}

function issueToken(User $user): string
{
    return (string) str(app(MagicLinkService::class)->issueLink($user))->after('/auth/magic-link/');
}

/**
 * Le TRE chiavi di sessione MFA-privilegiata all'istante di login dato: la
 * stessa scrittura di MagicLinkConfirmation::completeLogin dopo la challenge
 * TOTP superata. Condivisa dai test del tetto di sessione (#158) e di
 * quarantena/step-up (#174).
 *
 * @return array<string, mixed>
 */
function mfaSessionFor(User $user, Carbon $loginAt): array
{
    $secret = $user->getAppAuthenticationSecret();
    assert(is_string($secret) && $secret !== '');

    return [
        EnforceSessionLifetime::STARTED_AT_KEY => $loginAt->timestamp,
        EnforceSessionLifetime::MFA_VERIFIED_KEY => true,
        EnforceSessionLifetime::MFA_SECRET_HASH_KEY => hash('sha256', $secret),
    ];
}

/**
 * Inserisce una riga REALE nella tabella sessions: con SESSION_DRIVER=array
 * il runtime non vi scrive, ma la tabella esiste nel database di test
 * (migration 0001_01_01_000001) e la revoca di sessioni (#159) opera per SQL
 * diretto — è esattamente ciò che accade in produzione (driver database).
 */
function createSessionRowFor(User $user, string $sessionId, string $userAgent = 'Pest'): string
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => $userAgent,
        'payload' => base64_encode('test'),
        'last_activity' => now()->timestamp,
    ]);

    return $sessionId;
}

/**
 * Le action MFA vivono nel componente schema della pagina di profilo
 * (EditProfile::content → sezione multi-factor). Il mount via request
 * Livewire (Testable::mountAction/callAction) non risolve silenziosamente
 * le action dentro i componenti schema delle pagine in Filament 5.12
 * (resolveSchemaComponentAction dentro la request non trova la action),
 * mentre la stessa risoluzione in-memory sul componente renderizzato
 * funziona: i test pilotano il ciclo di vita dell'action direttamente
 * sull'istanza Livewire (#76).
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

function mfaMountDisableAction(Profile $component): void
{
    $component->mountAction('disableAppAuthentication', [], ['schemaComponent' => 'content']);
}

function mfaSetDisableCode(Profile $component, string $code): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['code'] = $code;
    $component->mountedActions = $mountedActions;
}

function mfaSetDisableRecoveryData(Profile $component, string $recoveryCode): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['useRecoveryCode'] = true;
    $mountedActions[0]['data']['recoveryCode'] = $recoveryCode;
    $component->mountedActions = $mountedActions;
}

function mfaMountRegenerateAction(Profile $component): void
{
    $component->mountAction('regenerateAppAuthenticationRecoveryCodes', [], ['schemaComponent' => 'content']);
}

function mfaSetRegenerateCode(Profile $component, string $code): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['code'] = $code;
    $component->mountedActions = $mountedActions;
}

/**
 * Monta la action "Cambia email" del profilo (#159): dal #178 è una
 * suffixAction del CAMPO email (HasAffixes), non più un belowContent.
 * Le affix actions si risolvono col contesto 'form.email': la traversa
 * HasComponents::getAction chiama $component->getAction() SOLO quando la
 * nestedContainerKey corrisponde alla chiave del campo — le suffix actions
 * non sono child components della traversa come lo era il belowContent.
 * Parte comunque da 'form' (e non da 'content'): l'EmbeddedSchema del form
 * renderizza lo schema per riferimento (HasEmbeddedView) senza esporlo come
 * child schema, quindi la traversata del content schema non raggiunge mai
 * i campi. Nel browser il bottone renderizzato porta il contesto corretto
 * dal vendor: solo l'helper in-memory ha bisogno della chiave esplicita.
 */
function mountEmailChangeAction(Profile $component): void
{
    $component->mountAction('changeEmail', [], ['schemaComponent' => 'form.email']);
}

/**
 * Stato dei dati della action montata: le action dentro i componenti schema
 * non accettano fillForm (è il form della pagina), il dato passa dalla
 * struttura mountedActions come per le action MFA.
 *
 * @param  array<string, mixed>  $data
 */
function setMountedActionData(Profile $component, array $data): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data'] = array_merge($mountedActions[0]['data'], $data);
    $component->mountedActions = $mountedActions;
}

function mfaSetRegenerateRecoveryData(Profile $component, string $recoveryCode): void
{
    $mountedActions = $component->mountedActions;

    assert(is_array($mountedActions) && isset($mountedActions[0]['data']));

    $mountedActions[0]['data']['useRecoveryCode'] = true;
    $mountedActions[0]['data']['recoveryCode'] = $recoveryCode;
    $component->mountedActions = $mountedActions;
}

/**
 * Monta la revoca singola di una sessione (#161): è una suffixAction della
 * riga TextEntry del dispositivo (stesso idioma del cambio email, #178) —
 * le affix actions si risolvono SOLO col contesto della chiave del campo
 * ospite, mai per traversa per nome dal root: HasComponents::getAction
 * chiama $component->getAction() solo quando la nestedContainerKey
 * corrisponde alla chiave del campo. La chiave e l'argomento portano il
 * SURROGATO sha256 dell'id (non reversibile — review security #161 s2:
 * l'id di sessione è il valore del cookie col driver database e non deve
 * finire nel markup). Nel browser il bottone renderizzato porta il
 * contesto corretto dal vendor: solo l'helper in-memory ha bisogno della
 * chiave esplicita.
 */
function mountRevokeSessionAction(Profile $component, string $sessionId): void
{
    $surrogate = SessionRevocation::surrogateFor($sessionId);

    $component->mountAction('revokeSession', ['session' => $surrogate], ['schemaComponent' => 'content.session-'.$surrogate]);
}
