<?php

declare(strict_types=1);

namespace App\Filament\Auth\MultiFactor\Actions;

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Support\SessionRevocation;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Controparte app-space di Filament\Auth\MultiFactor\App\Actions\DisableAppAuthenticationAction:
 * l'app è passwordless (#76), quindi il campo password corrente del vendor è
 * assente — la conferma per disattivare la MFA è il codice TOTP corrente
 * (verificato col secret salvato dell'utente, anti-replay attivo) oppure un
 * codice di recupero come seconda prova.
 */
class DisableAppAuthenticationAction
{
    public static function make(PawDeskAppAuthentication $appAuthentication): Action
    {
        $isRecoverable = $appAuthentication->isRecoverable();

        // Stessa disciplina del vendor e della action di attivazione app-space:
        // il tentativo di verifica del codice è rate-limitato per utente prima
        // della validazione del form (5 tentativi), sullo state path del campo code.
        $rateLimitAuthenticationAttempt = static function (string $codeStatePath): void {
            $rateLimitingKey = 'pawdesk:auth:disable_app_authentication:rate_limit:'.Filament::getUserScopedAuthIdentifier();

            if (RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
                throw ValidationException::withMessages([
                    $codeStatePath => 'Troppi tentativi. Riprova più tardi.',
                ]);
            }

            RateLimiter::hit($rateLimitingKey);
        };

        $getCodeStatePath = static function (Schema $schema): string {
            $code = $schema->getComponent('code');

            if (! $code instanceof OneTimeCodeInput) {
                throw new LogicException('The code input could not be found in the app authentication disable schema.');
            }

            return $code->getStatePath() ?? throw new LogicException('The code input state path could not be found in the app authentication disable schema.');
        };

        return Action::make('disableAppAuthentication')
            ->label('Disattiva autenticazione a due fattori')
            ->color('danger')
            ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE) ?? Heroicon::LockOpen)
            // Bottone e non link (richiesta titolare 01/12/2026): tutte le
            // azioni della card MFA hanno lo stesso peso visuale del
            // pulsante "Attiva" — solo il colore cambia per semantica (#76).
            ->button()
            ->modalWidth(Width::Medium)
            ->modalIcon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_MODAL) ?? Heroicon::OutlinedLockOpen)
            ->modalHeading('Disattiva autenticazione a due fattori')
            ->modalDescription('Per disattivare la MFA conferma con il codice corrente della tua app authenticator (o un codice di recupero).')
            ->schema([
                OneTimeCodeInput::make('code')
                    ->label('Codice corrente')
                    ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                        ->label('Usa un codice di recupero')
                        ->link()
                        ->action(fn (Set $set) => $set('useRecoveryCode', true))
                        ->visible(fn (): bool => $isRecoverable && (! $get('useRecoveryCode'))))
                    ->validationAttribute('codice corrente')
                    ->required(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                    // Coppia vendor (getChallengeFormComponents): nel percorso
                    // recovery il campo TOTP è escluso da dehydration E dalla
                    // validazione, così un futuro state cast che converte null
                    // in '' non farebbe fallire il recupero con "Il codice non
                    // è valido" (parity col campo code della action Cambia
                    // email, review laravel-specialist 03/12/2026, #159 m1).
                    ->dehydrated(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                    ->validatedWhenNotDehydrated(false)
                    ->rule(function () use ($appAuthentication): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($appAuthentication): void {
                            $user = Filament::auth()->user();

                            if (! $user instanceof HasAppAuthentication) {
                                $fail('Il codice non è valido. Riprova.');

                                return;
                            }

                            // Secret esplicito dallo stato salvato dell'utente e
                            // anti-replay sempre (#76): nessun secret volatile.
                            if (is_string($value) && $appAuthentication->verifyCode($value, $appAuthentication->getSecret($user), shouldPreventCodeReuse: true)) {
                                return;
                            }

                            $fail('Il codice non è valido. Riprova.');
                        };
                    }),
                TextInput::make('recoveryCode')
                    ->label('Codice di recupero')
                    ->validationAttribute('codice di recupero')
                    ->password()
                    ->revealable(Filament::arePasswordsRevealable())
                    ->autocomplete('one-time-code')
                    // Validate the normalized value without making the input natively required when a one-time code is used.
                    ->rule('required', fn (Get $get): bool => blank($get('code')))
                    ->rule(function () use ($appAuthentication): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($appAuthentication): void {
                            if (blank($value)) {
                                return;
                            }

                            $user = Filament::auth()->user();

                            if (! $user instanceof HasAppAuthenticationRecovery) {
                                $fail('Codice di recupero non valido.');

                                return;
                            }

                            if (is_string($value) && $appAuthentication->verifyRecoveryCode($value, $user)) {
                                return;
                            }

                            $fail('Codice di recupero non valido.');
                        };
                    })
                    ->visible(fn (Get $get): bool => $isRecoverable && $get('useRecoveryCode'))
                    ->live(onBlur: true),
            ])
            ->beforeFormValidated(function (HasActions&HasSchemas $livewire) use ($getCodeStatePath, $rateLimitAuthenticationAttempt): void {
                $mountedActionSchemaName = $livewire->getMountedActionSchemaName();

                if ($mountedActionSchemaName === null) {
                    throw new LogicException('The mounted app authentication disable schema could not be found.');
                }

                $mountedActionSchema = $livewire->getSchema($mountedActionSchemaName);

                if ($mountedActionSchema === null) {
                    throw new LogicException('The mounted app authentication disable schema could not be found.');
                }

                $rateLimitAuthenticationAttempt($getCodeStatePath($mountedActionSchema));
            })
            ->modalSubmitAction(fn (Action $action) => $action
                ->label('Disattiva')
                // Icona coerente col link della card (lucchetto aperto) e con
                // il pulsante "Attiva" del setup: ogni conferma MFA nel
                // profilo porta la propria icona (#76).
                ->icon(Heroicon::OutlinedLockOpen))
            ->action(function () use ($appAuthentication, $isRecoverable): void {
                /** @var Authenticatable&HasAppAuthentication&HasAppAuthenticationRecovery $user */
                $user = Filament::auth()->user();

                DB::transaction(function () use ($appAuthentication, $isRecoverable, $user): void {
                    $appAuthentication->saveSecret($user, null);

                    if ($isRecoverable) {
                        $appAuthentication->saveRecoveryCodes($user, null);
                    }
                });

                // L'attore ha appena dimostrato il possesso del fattore
                // (TOTP o codice di recupero verificati): la sua sessione
                // corrente resta, le altre muoiono — un cookie rubato non può
                // restare attivo su un account che ha appena perso la
                // protezione forte (#159).
                SessionRevocation::revokeOthersFor($user);

                Notification::make()
                    ->title('Autenticazione a due fattori disattivata')
                    ->success()
                    ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_NOTIFICATION) ?? Heroicon::OutlinedLockOpen)
                    ->send();
            })
            ->rateLimit(5);
    }
}
