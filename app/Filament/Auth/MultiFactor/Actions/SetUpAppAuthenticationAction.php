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
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

class SetUpAppAuthenticationAction
{
    public static function make(PawDeskAppAuthentication $appAuthentication): Action
    {
        // Stessa disciplina del vendor: il tentativo di verifica del codice è
        // rate-limitato per utente prima della validazione (5 tentativi).
        $rateLimitCodeAttempt = static function (string $codeStatePath): void {
            $key = 'pawdesk:auth:set_up_app_authentication:rate_limit:'.Filament::getUserScopedAuthIdentifier();

            if (RateLimiter::tooManyAttempts($key, maxAttempts: 5)) {
                throw ValidationException::withMessages([
                    $codeStatePath => 'Troppi tentativi. Riprova più tardi.',
                ]);
            }

            RateLimiter::hit($key);
        };

        $getCodeStatePath = static function (Schema $schema): string {
            $code = $schema->getComponent('code');

            if (! $code instanceof OneTimeCodeInput) {
                throw new LogicException('The code input could not be found in the app authentication setup schema.');
            }

            return $code->getStatePath() ?? throw new LogicException('The code input state path could not be found in the app authentication setup schema.');
        };

        // Gli argomenti cifrati sono prodotti da questa stessa action al
        // mount (encrypt([...])): qui si verifica solo che il decrypt
        // restituisca la shape attesa.
        $getEncryptedArguments = static function (array $arguments): array {
            $encrypted = decrypt($arguments['encrypted'] ?? encrypt([]));

            assert(is_array($encrypted));

            return $encrypted;
        };

        $getSecret = static function (Action $action) use ($getEncryptedArguments): string {
            $arguments = $getEncryptedArguments($action->getArguments());

            $secret = $arguments['secret'] ?? null;

            assert(is_string($secret));

            return $secret;
        };

        $getRecoveryCodes = static function (Action $action) use ($getEncryptedArguments): array {
            $arguments = $getEncryptedArguments($action->getArguments());

            /** @var array<string> $recoveryCodes */
            $recoveryCodes = $arguments['recoveryCodes'] ?? [];

            return $recoveryCodes;
        };

        return Action::make('setUpAppAuthentication')
            ->label('Attiva autenticazione a due fattori')
            ->color('primary')
            ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP) ?? Heroicon::LockClosed)
            // Pulsante e non link (le action di manutenzione sotto restano
            // link): nella card da vuoto è l'unico invito all'azione e deve
            // avere il peso visivo di una CTA primaria, come nei resource
            // del design system (#76).
            ->button()
            ->mountUsing(function (HasActions $livewire, Schema $schema) use ($appAuthentication): void {
                $schema->fill();

                $livewire->mergeMountedActionArguments([
                    'encrypted' => encrypt([
                        'secret' => $appAuthentication->generateSecret(),
                        ...($appAuthentication->isRecoverable()
                            ? ['recoveryCodes' => $appAuthentication->generateRecoveryCodes()]
                            : []),
                        'userKey' => Filament::getUserScopedAuthIdentifier(),
                    ]),
                ]);
            })
            ->modalWidth(Width::Large)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalIcon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP_MODAL) ?? Heroicon::OutlinedLockClosed)
            ->modalIconColor('primary')
            ->modalHeading('Attiva autenticazione a due fattori')
            ->modalDescription(new HtmlString(Blade::render(
                'Proteggi il tuo account con un codice a tempo dalla tua app authenticator. La casella email resta il primo fattore: la MFA ne copre la compromissione.',
            )))
            ->modifyWizardUsing(function (Wizard $wizard): void {
                $wizard
                    // Header nascosto: il flusso è lineare (QR → codici di
                    // recupero) e la numerica appesantirebbe il modal.
                    ->hiddenHeader()
                    // Frecce direzionali sui pulsanti del wizard: dettaglio
                    // nativo del design system, nextAction/previousAction sono
                    // i punti di estensione pubblici del Wizard vendor (#76).
                    ->nextAction(fn (Action $action) => $action->icon(Heroicon::OutlinedChevronRight))
                    ->previousAction(fn (Action $action) => $action->icon(Heroicon::OutlinedChevronLeft));
            })
            ->steps(fn (Action $action): array => [
                Step::make('app')
                    ->label('App authenticator')
                    ->beforeValidation(function (Step $component) use ($getCodeStatePath, $rateLimitCodeAttempt): void {
                        $childSchema = $component->getChildSchema();

                        if (! $childSchema instanceof Schema) {
                            throw new LogicException('The app authentication setup step schema could not be found.');
                        }

                        $rateLimitCodeAttempt($getCodeStatePath($childSchema));
                    })
                    ->schema([
                        Group::make([
                            Text::make('Scansiona il QR code con la tua app authenticator (es. Google Authenticator, 1Password).')
                                ->color('neutral'),
                            Image::make(
                                url: fn (): string => $appAuthentication->generateQrCodeDataUri($getSecret($action)),
                                alt: 'QR code di configurazione',
                            )
                                ->imageHeight('12rem')
                                ->alignCenter(),
                            Flex::make([
                                Text::make('In alternativa, inserisci manualmente questa chiave:')
                                    ->color('neutral')
                                    ->grow(false),
                                Text::make(fn (): string => $getSecret($action))
                                    ->fontFamily(FontFamily::Mono)
                                    ->color('neutral')
                                    ->copyable()
                                    ->copyMessage('Chiave copiata')
                                    ->grow(false),
                            ])->from('sm'),
                        ])
                            ->dense(),
                        OneTimeCodeInput::make('code')
                            ->label('Codice di verifica')
                            ->submitOnCompletion()
                            ->validationAttribute('codice di verifica')
                            ->required()
                            ->rule(function () use ($action, $appAuthentication, $getSecret): Closure {
                                return function (string $attribute, #[SensitiveParameter] $value, Closure $fail) use ($action, $appAuthentication, $getSecret): void {
                                    assert(is_string($value));

                                    // Secret esplicito ma SENZA anti-replay, fedele al
                                    // vendor (#76): il wizard di Filament rivalida tutti i
                                    // passi al submit dopo aver già validato il passo QR al
                                    // passaggio 'avanti', quindi la stessa verifica gira due
                                    // volte e shouldPreventCodeReuse rifiuterebbe il timestep
                                    // appena consumato. Qui non c'è ancora nessun secret
                                    // salvato da proteggere: il codice è solo prova di
                                    // possesso pre-salvataggio. Il replay-protection resta
                                    // vivo dove il secret è attivo (challenge, disattivazione,
                                    // rigenerazione — form singoli a validazione unica).
                                    // Il decrypt resta lazy come nel vendor: gli argomenti
                                    // cifrati esistono solo dopo il mount.
                                    if ($appAuthentication->verifyCode($value, $getSecret($action))) {
                                        return;
                                    }

                                    $fail('Il codice non è valido. Riprova.');
                                };
                            }),
                    ]),
                Step::make('recovery')
                    ->label('Codici di recupero')
                    ->schema([
                        Text::make('Conserva questi codici di recupero in un posto sicuro: ognuno può essere usato una sola volta se perdi l\'accesso alla tua app authenticator.')
                            ->weight(FontWeight::Bold)
                            ->color('neutral'),
                        UnorderedList::make(fn (): array => array_map(
                            fn (string $recoveryCode): Component => Text::make($recoveryCode)
                                ->fontFamily(FontFamily::Mono)
                                ->size(TextSize::ExtraSmall)
                                ->color('neutral'),
                            $getRecoveryCodes($action),
                        ))
                            ->size(TextSize::ExtraSmall),
                        Text::make(function () use ($action, $getRecoveryCodes): Htmlable {
                            $recoveryCodes = $getRecoveryCodes($action);

                            // Struttura vendor recovery-codes-modal-content
                            // actions.0/1/2 ("Click to copy or download all
                            // the codes at once.") in italiano naturale (#4, #76).
                            return new HtmlString(
                                'Fai clic su '
                                .Action::make('copy')
                                    ->label('Copia i codici')
                                    ->link()
                                    ->alpineClickHandler('window.navigator.clipboard.writeText('.Js::from(implode(PHP_EOL, $recoveryCodes)).'); $tooltip('.Js::from('Codici copiati').', { theme: $store.theme });')
                                    ->toHtml()
                                .' oppure '
                                .Action::make('download')
                                    ->label('Scarica i codici')
                                    ->link()
                                    ->url('data:application/octet-stream,'.urlencode(implode(PHP_EOL, $recoveryCodes)))
                                    ->extraAttributes(['download' => 'recovery-codes.txt'])
                                    ->toHtml()
                                .' per salvarli tutti in una volta.'
                            );
                        }),
                    ])
                    ->visible($appAuthentication->isRecoverable()),
            ])
            // Secondo canale del limiter, come nel vendor e nella action di
            // disattivazione app-space: anche il submit del wizard intero
            // ripassa dal rate limit sul state path del campo code (#2, #76).
            ->beforeFormValidated(function (HasActions&HasSchemas $livewire) use ($getCodeStatePath, $rateLimitCodeAttempt): void {
                $mountedActionSchemaName = $livewire->getMountedActionSchemaName();

                if ($mountedActionSchemaName === null) {
                    throw new LogicException('The mounted app authentication setup schema could not be found.');
                }

                $mountedActionSchema = $livewire->getSchema($mountedActionSchemaName);

                if ($mountedActionSchema === null) {
                    throw new LogicException('The mounted app authentication setup schema could not be found.');
                }

                $rateLimitCodeAttempt($getCodeStatePath($mountedActionSchema));
            })
            ->modalSubmitAction(fn (Action $action) => $action
                ->label('Attiva')
                ->icon(Heroicon::OutlinedShieldCheck))
            ->action(function (array $arguments) use ($appAuthentication, $getEncryptedArguments): void {
                /** @var Authenticatable&HasAppAuthentication&HasAppAuthenticationRecovery $user */
                $user = Filament::auth()->user();

                $encrypted = $getEncryptedArguments($arguments);

                if (Filament::getUserScopedAuthIdentifier($user) !== $encrypted['userKey']) {
                    // Gli argomenti cifrati non possono passare tra utenti (#76).
                    return;
                }

                $secret = $encrypted['secret'] ?? null;

                assert(is_string($secret));

                DB::transaction(function () use ($appAuthentication, $encrypted, $secret, $user): void {
                    $appAuthentication->saveSecret($user, $secret);

                    if ($appAuthentication->isRecoverable()) {
                        // Ramo di persistenza senza fallback silenzioso: un
                        // provider recoverable che riceve argomenti cifrati
                        // privi dei recovery codes è una configurazione rotta
                        // — fallire esplicito, non salvare zero codici (#3, #76).
                        if (! isset($encrypted['recoveryCodes'])) {
                            throw new LogicException('The recovery codes could not be found in the encrypted app authentication setup arguments.');
                        }

                        /** @var array<string> $recoveryCodes */
                        $recoveryCodes = $encrypted['recoveryCodes'];

                        $appAuthentication->saveRecoveryCodes($user, $recoveryCodes);
                    }
                });

                Notification::make()
                    ->title('Autenticazione a due fattori attiva')
                    ->success()
                    ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP_NOTIFICATION) ?? Heroicon::OutlinedLockClosed)
                    ->send();
            })
            ->rateLimit(5);
    }
}
