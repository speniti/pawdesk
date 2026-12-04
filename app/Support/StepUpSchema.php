<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Builder condiviso della challenge step-up TOTP (#159, #160): la coppia
 * vendor OneTimeCodeInput (con toggle "Usa un codice di recupero") più
 * TextInput del codice di recupero, con le discipline stabilite dalla
 * review security di #159 — verifica anti-replay sul secret salvato
 * (nessun secret volatile), codice di recupero come prova alternativa,
 * rate limit per utente PRIMA della validazione (il tetto non consuma il
 * fattore) e secondo canale ->rateLimit() per submit.
 *
 * La visibilità esterna ($visible) è anche la PORTA DELLA VALIDAZIONE: un
 * componente schema nascosto è escluso da validazione e dehydration
 * (schemas/src/Concerns/CanBeValidated.php:110, isHiddenAndNotDehydrated-
 * WhenHidden) — chi non deve dimostrare il fattore non viene bloccato né
 * limitato. Un payload Livewire contraffatto può "attivare" i campi solo
 * ponendo nello STESSO stato la condizione di visibilità (es. role=admin),
 * e a quel punto il codice è davvero richiesto: fail-closed per
 * costruzione.
 */
final class StepUpSchema
{
    /**
     * Il tetto condiviso dai DUE canali limiter: la soglia del canale
     * per-utente (rateLimitHook, pre-validazione) e il cap del canale
     * vendor (rateLimitCap, per submit) devono restare sincronizzati
     * (review laravel-specialist #160 s1, precedent MagicLinkRateLimit).
     */
    private const int MAX_ATTEMPTS = 5;

    /**
     * Il provider AppAuthentication del pannello con MFA ATTIVA per l'utente
     * operante, o null quando non c'è nessun secondo fattore richiedibile
     * (nessuna enrollment o provider assente): in quel caso la challenge
     * non viene montata affatto e l'operazione resta un click — la detection
     * asincrona (notifica) copre il caso (#160).
     *
     * @return array{provider: AppAuthentication, user: User}|null
     */
    public static function challengeForOperatingUser(): ?array
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $provider = collect(Filament::getMultiFactorAuthenticationProviders())
            ->first(fn (MultiFactorAuthenticationProvider $candidate): bool => $candidate instanceof AppAuthentication);

        if (! $provider instanceof AppAuthentication || ! $provider->isEnabled($user)) {
            return null;
        }

        return ['provider' => $provider, 'user' => $user];
    }

    /**
     * I componenti della challenge da scodare allo schema ospite.
     *
     * @param  bool|Closure(Get, ?Model): bool  $visible
     *                                                    condizione esterna di montaggio (default: sempre — profilo
     *                                                    #159); la visibilità del campo di recupero è la congiunzione
     *                                                    di questa e del percorso recovery interno.
     * @return list<Component>
     */
    public static function make(AppAuthentication $provider, User $user, bool|Closure $visible = true): array
    {
        $isRecoverable = $provider->isRecoverable();

        $outerVisible = static function (Get $get, ?Model $record) use ($visible): bool {
            if (is_bool($visible)) {
                return $visible;
            }

            return (bool) $visible($get, $record);
        };

        $codeInput = OneTimeCodeInput::make('code')
            ->label('Codice corrente')
            ->visible($outerVisible)
            ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                ->label('Usa un codice di recupero')
                ->link()
                ->action(fn (Set $set) => $set('useRecoveryCode', true))
                ->visible(fn (): bool => $isRecoverable && (! $get('useRecoveryCode'))))
            ->validationAttribute('codice corrente')
            // Coppia vendor (getChallengeFormComponents): nel percorso
            // recovery il campo TOTP è escluso da dehydration E dalla
            // validazione — un futuro state cast che converte null in ''
            // non farebbe fallire il recupero con "Il codice non è valido"
            // (#159, review laravel-specialist m1).
            ->required(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
            ->dehydrated(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
            ->validatedWhenNotDehydrated(false)
            ->rule(function () use ($provider, $user): Closure {
                return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($provider, $user): void {
                    // Secret esplicito dallo stato salvato dell'utente e
                    // anti-replay sempre (#76).
                    if (is_string($value) && $provider->verifyCode($value, $provider->getSecret($user), shouldPreventCodeReuse: true)) {
                        return;
                    }

                    $fail('Il codice non è valido. Riprova.');
                };
            });

        $recoveryCodeInput = TextInput::make('recoveryCode')
            ->label('Codice di recupero')
            ->validationAttribute('codice di recupero')
            ->password()
            ->revealable(Filament::arePasswordsRevealable())
            ->autocomplete('one-time-code')
            // Validate the normalized value without making the input natively required when a one-time code is used.
            ->rule('required', fn (Get $get): bool => blank($get('code')))
            ->rule(function () use ($provider, $user): Closure {
                return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($provider, $user): void {
                    if (blank($value)) {
                        return;
                    }

                    if (is_string($value) && $provider->verifyRecoveryCode($value, $user)) {
                        return;
                    }

                    $fail('Codice di recupero non valido.');
                };
            })
            ->visible(fn (Get $get, ?Model $record): bool => $outerVisible($get, $record) && $isRecoverable && (bool) $get('useRecoveryCode'))
            ->live(onBlur: true);

        return [$codeInput, $recoveryCodeInput];
    }

    /**
     * Il secondo canale per `->rateLimit()` dell'action ospite: MAX_ATTEMPTS
     * tentativi SOLO quando la challenge è montata (per ruoli Staff il
     * canale resta chiuso), chiave per azione+sessione gestita dal vendor.
     */
    public static function rateLimitCap(): Closure
    {
        return static function (HasActions&HasSchemas $livewire): ?int {
            return self::resolveMountedCodeInput($livewire)->isHidden() ? null : self::MAX_ATTEMPTS;
        };
    }

    /**
     * La closure per `beforeFormValidated` dell'action ospite: risolve il
     * campo code dallo schema montato (pagina O tabella — in Filament 5 le
     * table action vivono nel medesimo pipeline mountedActions), salta
     * l'incarico quando la challenge è nascosta (nessun consumo per le
     * operazioni ordinarie) e altrimenti impone il tetto per utente PRIMA
     * della validazione, con l'errore puntato sul campo.
     */
    public static function rateLimitHook(string $keyPrefix): Closure
    {
        return static function (HasActions&HasSchemas $livewire) use ($keyPrefix): void {
            $codeInput = self::resolveMountedCodeInput($livewire);

            if ($codeInput->isHidden()) {
                return;
            }

            $rateLimitKey = $keyPrefix.Filament::getUserScopedAuthIdentifier();

            if (RateLimiter::tooManyAttempts($rateLimitKey, maxAttempts: self::MAX_ATTEMPTS)) {
                throw ValidationException::withMessages([
                    $codeInput->getStatePath() ?? 'code' => 'Troppi tentativi. Riprova più tardi.',
                ]);
            }

            RateLimiter::hit($rateLimitKey);
        };
    }

    /**
     * ACCOPPIAMENTO (review security #160 s2): questo resolver presume che
     * gli hook (rateLimitHook/rateLimitCap) e i componenti di make() vengano
     * attaccati dalla STESSA chiamata a challengeForOperatingUser() nella
     * STESSA request — oggi vero per costruzione in ManageUsers, UsersTable
     * e UserForm. Se un futuro refactor li disallineasse (hook senza
     * componenti), il LogicException qui rende l'operazione IMPOSSIBILE ma
     * mai pericolosa: la scelta è deliberatamente fail-loud (500) e non
     * no-op, perché per una porta di sicurezza la degradazione silenziosa
     * (challenge saltata senza rompere nulla) sarebbe fail-open.
     */
    private static function resolveMountedCodeInput(HasActions&HasSchemas $livewire): OneTimeCodeInput
    {
        $mountedActionSchemaName = $livewire->getMountedActionSchemaName();

        if ($mountedActionSchemaName === null) {
            throw new LogicException('The mounted step-up schema could not be found.');
        }

        $mountedActionSchema = $livewire->getSchema($mountedActionSchemaName);

        if (! $mountedActionSchema instanceof Schema) {
            throw new LogicException('The mounted step-up schema could not be found.');
        }

        // withHidden: il campo nascosto (challenge non montata per il ruolo
        // Staff o per l'edit senza promozione) deve essere TROVATO per poter
        // essere riconosciuto come nascosto — il default escluderebbe i
        // componenti invisibili dalla ricerca.
        $codeInput = $mountedActionSchema->getComponent('code', withHidden: true);

        if (! $codeInput instanceof OneTimeCodeInput) {
            throw new LogicException('The code input could not be found in the step-up schema.');
        }

        return $codeInput;
    }
}
