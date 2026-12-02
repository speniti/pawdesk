<?php

declare(strict_types=1);

namespace App\Filament\Auth\MultiFactor\Actions;

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Controparte app-space di Filament\Auth\MultiFactor\App\Actions\RegenerateAppAuthenticationRecoveryCodesAction:
 * l'app è passwordless (#76), quindi il campo password corrente del vendor è
 * assente — la conferma per rigenerare i codici di recupero è il codice TOTP
 * corrente (verificato col secret salvato dell'utente, anti-replay attivo)
 * oppure un codice di recupero come seconda prova (spec #76: il vendor non
 * offre il recovery code su Regenerate).
 */
class RegenerateAppAuthenticationRecoveryCodesAction
{
    public static function make(PawDeskAppAuthentication $appAuthentication): Action
    {
        $isRecoverable = $appAuthentication->isRecoverable();

        // Stessa disciplina del vendor e delle action di attivazione e
        // disattivazione app-space: il tentativo di verifica del codice è
        // rate-limitato per utente prima della validazione del form
        // (5 tentativi), sullo state path del campo code.
        $rateLimitAuthenticationAttempt = static function (string $codeStatePath): void {
            $rateLimitingKey = 'pawdesk:auth:regenerate_recovery_codes:rate_limit:'.Filament::getUserScopedAuthIdentifier();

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
                throw new LogicException('The code input could not be found in the app authentication regenerate schema.');
            }

            return $code->getStatePath() ?? throw new LogicException('The code input state path could not be found in the app authentication regenerate schema.');
        };

        return Action::make('regenerateAppAuthenticationRecoveryCodes')
            ->label('Rigenera codici di recupero')
            ->color('gray')
            ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES) ?? Heroicon::ArrowPath)
            // Bottone e non link (richiesta titolare 01/12/2026): tutte le
            // azioni della card MFA hanno lo stesso peso visuale del
            // pulsante "Attiva" — solo il colore cambia per semantica (#76).
            ->button()
            ->modalWidth(Width::Large)
            ->modalIcon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES_MODAL) ?? Heroicon::OutlinedArrowPath)
            ->modalIconColor('primary')
            ->modalHeading('Rigenera codici di recupero')
            ->modalDescription('Genera nuovi codici di recupero confermando con il codice corrente della tua app authenticator. I codici precedenti diventano inutilizzabili.')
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
                    throw new LogicException('The mounted app authentication regenerate schema could not be found.');
                }

                $mountedActionSchema = $livewire->getSchema($mountedActionSchemaName);

                if ($mountedActionSchema === null) {
                    throw new LogicException('The mounted app authentication regenerate schema could not be found.');
                }

                $rateLimitAuthenticationAttempt($getCodeStatePath($mountedActionSchema));
            })
            ->modalSubmitAction(fn (Action $action) => $action
                ->label('Rigenera')
                ->color('danger')
                // Icona coerente col link della card (freccia di ciclo) e con
                // i pulsanti "Attiva"/"Disattiva": ogni conferma MFA nel
                // profilo porta la propria icona (#76).
                ->icon(Heroicon::OutlinedArrowPath))
            ->action(function (Action $action, HasActions $livewire) use ($appAuthentication): void {
                $recoveryCodes = $appAuthentication->generateRecoveryCodes();

                /** @var Authenticatable&HasAppAuthentication&HasAppAuthenticationRecovery $user */
                $user = Filament::auth()->user();

                $appAuthentication->saveRecoveryCodes($user, $recoveryCodes);

                $livewire->mountAction('showNewRecoveryCodes', arguments: [
                    'recoveryCodes' => $recoveryCodes,
                ]);

                Notification::make()
                    ->title('Nuovi codici di recupero generati')
                    ->success()
                    ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES_NOTIFICATION) ?? Heroicon::OutlinedArrowPath)
                    ->send();
            })
            ->registerModalActions([
                Action::make('showNewRecoveryCodes')
                    ->modalHeading('Nuovi codici di recupero')
                    ->modalDescription('Conserva i seguenti codici di recupero in un posto sicuro. Vengono mostrati una sola volta, ma ti serviranno se perdi l\'accesso alla tua app authenticator:')
                    ->schema(fn (array $arguments) => [
                        Group::make([
                            UnorderedList::make(fn (): array => array_map(
                                fn (string $recoveryCode): Component => Text::make($recoveryCode)
                                    ->fontFamily(FontFamily::Mono)
                                    ->size('xs')
                                    ->color('neutral'),
                                $arguments['recoveryCodes'],
                            ))
                                ->size('xs'),
                            Text::make(fn (): Htmlable => new HtmlString(
                                // Frase identica alla variante dello step
                                // recovery del setup: un solo copy per entrambi
                                // i contesti, come nel vendor (#76).
                                'Fai clic su '.
                                ' '.
                                Action::make('copy')
                                    ->label('Copia i codici')
                                    ->link()
                                    ->alpineClickHandler('
                                        window.navigator.clipboard.writeText('.Js::from(implode(PHP_EOL, $arguments['recoveryCodes'])).')
                                        $tooltip('.Js::from('Codici copiati').', {
                                            theme: $store.theme,
                                        })
                                    ')
                                    ->toHtml().
                                ' '.
                                'oppure'.
                                ' '.
                                Action::make('download')
                                    ->label('Scarica i codici')
                                    ->link()
                                    ->url('data:application/octet-stream,'.urlencode(implode(PHP_EOL, $arguments['recoveryCodes'])))
                                    ->extraAttributes(['download' => 'recovery-codes.txt'])
                                    ->toHtml().
                                ' '.
                                'per salvarli tutti in una volta.'
                            )),
                        ])
                            ->dense(),
                    ])
                    ->modalWidth(Width::Large)
                    ->closeModalByClickingAway(false)
                    ->closeModalByEscaping(false)
                    ->modalCloseButton(false)
                    ->modalSubmitAction(fn (Action $action) => $action
                        ->label('Chiudi')
                        ->color('danger'))
                    ->modalCancelAction(false)
                    ->cancelParentActions(),
            ])
            ->rateLimit(5);
    }
}
