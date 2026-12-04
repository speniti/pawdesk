<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Services\PendingEmailService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * In a passwordless app the email IS the account identity, so an email
 * change is never applied directly anywhere: the Users resource accepts an
 * email only at creation, and the dedicated "Cambia email" action (#159)
 * just queues a confirmation magic link to the new address (plus a notice
 * to the current one). With MFA active the request requires a step-up TOTP
 * or recovery code: a stolen cookie alone cannot move the account identity.
 * The change is applied by PendingEmailService only when the link is
 * confirmed.
 */
class Profile extends EditProfile
{
    // La SimplePage del vendor centrerebbe il contenuto su Width::Large
    // (512px): una colonna sottile che spreca metà schermo. 4xl (896px)
    // usa lo spazio senza allungare i campi form fino ai margini delle
    // pagine del pannello (7xl) (#76).
    protected Width|string|null $maxContentWidth = Width::FourExtraLarge;

    /**
     * OVERRIDE DOCUMENTATO del content() vendor (#[Unexposed]): il metodo
     * vendor costruisce la sezione MFA SENZA supporto per la descrizione e
     * con una formula visiva diversa dalla sezione identità — il titolare
     * ha chiesto sezioni UNIFORMI ("stesso componente e breve descrizione",
     * 01/12/2026). Entrambe le sezioni sono quindi costruite qui con la
     * STESSA API: label overline + descrizione breve + compact + divided +
     * secondary. A ogni upgrade Filament confrontare con vendor
     * EditProfile::content() e getMultiFactorAuthenticationContentComponent()
     * (Appendix A della spec #76).
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->label('Dati personali')
                ->description('Il nome e l\'indirizzo email con cui accedi al pannello.')
                ->compact()
                ->divided()
                ->secondary()
                ->schema([
                    // Il Form vendor porta con sé i campi (form()) e le
                    // azioni Salva / Torna alla dashboard in fondo alla
                    // card (#76).
                    $this->getFormContentComponent(),
                ]),
            $this->getMultiFactorSection(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        // La regola sta dove si agisce: sul campo email (suffixAction,
        // HasAffixes — Field.php:627-630). Il vendor tipa il ritorno come
        // Component: il campo reale è un TextInput
        // (EditProfile::getEmailFormComponent), assert per il narrowing
        // richiesto da phpstan (#76).
        $emailFormComponent = $this->getEmailFormComponent();

        assert($emailFormComponent instanceof TextInput);

        // Campi IMPILATI uno sotto l'altro (richiesta titolare
        // 01/12/2026): niente colonne. La Section "Dati personali" che
        // incornicia questi campi vive in content() — così è costruita
        // con la STESSA API della sezione MFA sotto (uniformità) (#76).
        return $schema
            ->components([
                ...$this->pendingEmailChangeCallout(),
                $this->getNameFormComponent(),
                $emailFormComponent
                    // Sola lettura (#159): disabled è solo client-side, quindi
                    // dehydrated(false) esclude l'email anche dallo stato
                    // server-side — una request Livewire contraffatta non può
                    // scrivere l'identità via save. Il cambio passa solo dalla
                    // action dedicata (eventuale step-up TOTP inclusa).
                    ->disabled()
                    ->dehydrated(false)
                    // La CTA vive DENTRO il campo (suffixAction del vendor,
                    // #178): cliccabile su campo disabled (le affix actions
                    // sono filtrate solo da isVisible, mai da isDisabled —
                    // Field.php:627-630) e integrata nel flusso del form,
                    // al posto del blocco belowContent che la staccava
                    // visivamente. Le suffix actions entrano in cacheActions
                    // (HasActions.php:122-127): il mount della modal resta
                    // identico.
                    ->suffixAction($this->getEmailChangeAction()),
            ]);
    }

    // La SimplePage non ha slot d'intestazione: il subheading (renderizzato
    // sotto il titolo come Htmlable, quindi non escapato) è il punto
    // pubblico per la via di ritorno esplicita — la pagina è fuori dal
    // layout del pannello (solo avatar in alto a destra) e senza di essa
    // l'unico modo per uscire era il bottone in fondo (#76).
    public function getSubheading(): string|Htmlable|null
    {
        return new HtmlString(Blade::render(
            '<x-filament::link href="{{ $url }}" icon="heroicon-o-arrow-left">Torna alla dashboard</x-filament::link>',
            ['url' => filament()->getUrl()],
        ));
    }

    protected function getCancelFormAction(): Action
    {
        // L'"Indietro" del vendor è history.back() col referrer: qui il
        // comportamento deve combaciare con l'etichetta, quindi URL
        // esplicito del pannello (dashboard) (#76).
        return Action::make('backToDashboard')
            ->label('Torna alla dashboard')
            ->color('gray')
            ->icon(Heroicon::OutlinedArrowLeft)
            ->url(filament()->getUrl());
    }

    // Il "Salva" di EditProfile è testo nudo per design del vendor (nessun
    // alias FilamentIcon esiste per questo bottone): qui l'icona esplicita
    // allinea il pulsante alla UI delle azioni MFA del profilo (#76).
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->icon(Heroicon::OutlinedCheckCircle);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // L'identità non passa MAI dal save del form: il campo è già
        // dehydrated(false), questo unset è la difesa in profondità lato save
        // se l'email venisse mai reintrodotta nello stato da un refactor o
        // plugin — il handleRecordUpdate del vendor fa fill($data) e
        // la scriverebbe direttamente (review security-engineer
        // 03/12/2026, #159 m2).
        unset($data['email']);

        return parent::handleRecordUpdate($record, $data);
    }

    /**
     * La action richiede lo step-up TOTP SOLO con MFA attiva: senza MFA non
     * c'è alcun secondo fattore da richiedere e il flusso resta un click
     * (la verifica di possesso della nuova casella arriva comunque dal link
     * di conferma).
     */
    private function getEmailChangeAction(): Action
    {
        $user = $this->getUser();

        if (! $user instanceof User) {
            return Action::make('changeEmail')->hidden();
        }

        $provider = collect(Filament::getMultiFactorAuthenticationProviders())
            ->first(fn (MultiFactorAuthenticationProvider $candidate): bool => $candidate instanceof AppAuthentication);

        $mfaRequired = $provider !== null && $provider->isEnabled($user);

        $rateLimitAuthenticationAttempt = static function (string $codeStatePath): void {
            $rateLimitingKey = 'pawdesk:auth:email_change:rate_limit:'.Filament::getUserScopedAuthIdentifier();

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
                throw new LogicException('The code input could not be found in the email change schema.');
            }

            return $code->getStatePath() ?? throw new LogicException('The code input state path could not be found in the email change schema.');
        };

        $schema = [
            TextInput::make('newEmail')
                ->label('Nuovo indirizzo email')
                ->email()
                ->required()
                // Stesse discipline del campo email vendor: oltre 255 caratteri
                // la colonna users.email tronca/rifiuta al momento del save e
                // la pagina pubblica di conferma prenderebbe un 500; '<>' non
                // devono raggiungere routing e header mail
                // (review security-engineer 03/12/2026, #159 m3).
                ->maxLength(255)
                ->notRegex('/[<>]/')
                ->validationAttribute('nuovo indirizzo email')
                ->autocomplete('email')
                // Le stesse semantiche del vecchio flusso via form (#159):
                // trim esplicito, una variante di maiuscole della casella
                // attuale è lo STESSO mailbox (rifiutato subito, non un ciclo
                // di verifica) e l'indirizzo deve essere libero su tutto il
                // pannello — la corsa con un'altra registrazione resta
                // coperta da applyChange, qui è solo la prima linea.
                ->rule(function () use ($user): Closure {
                    return function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                        $requested = mb_trim((string) $value);

                        if ($requested === '') {
                            return; // required copre il vuoto.
                        }

                        if (Str::lower($requested) === Str::lower(mb_trim((string) $user->email))) {
                            $fail('Questo è già il tuo indirizzo email attuale.');

                            return;
                        }

                        if (User::query()->where('email', $requested)->whereKeyNot($user->getKey())->exists()) {
                            $fail('Questo indirizzo email è già in uso.');
                        }
                    };
                }),
        ];

        $action = Action::make('changeEmail')
            ->label('Cambia email')
            ->color('primary')
            ->icon(Heroicon::OutlinedEnvelope)
            // Link (richiesta titolare 04/12/2026, #178): azione secondaria
            // agganciata a un campo — l'idioma del vendor per i link su campo
            // è ->link() (cf. "Usa un codice di recupero" in
            // AppAuthentication). Senza URL il tag resta <button> con lo
            // stesso wire:click della view bottone: cambia solo il peso
            // visuale (link.css: text-sm, niente padding).
            ->link()
            ->modalWidth(Width::Medium)
            ->modalHeading('Cambia email')
            ->modalDescription('Il cambio richiede la conferma tramite link inviato al nuovo indirizzo.')
            ->schema($schema)
            // Secondo canale del limiter, come nelle action MFA: anche il
            // submit senza codice (o le richieste ripetute dell'email) passa
            // dal tetto di 5 (#159).
            ->rateLimit(5)
            ->modalSubmitAction(fn (Action $submitAction) => $submitAction
                ->label('Invia il link di conferma')
                ->icon(Heroicon::OutlinedPaperAirplane))
            ->action(function (array $data) use ($user): void {
                $this->requestEmailChange($user, mb_trim((string) ($data['newEmail'] ?? '')));
            });

        if (! $mfaRequired || ! $provider instanceof AppAuthentication) {
            return $action;
        }

        $isRecoverable = $provider->isRecoverable();

        // Lo step-up replica la disciplina della action di disattivazione
        // MFA (#76): codice corrente con anti-replay sul secret salvato,
        // codice di recupero come prova alternativa, rate limit per utente
        // PRIMA della validazione del form (5 tentativi) (#159).
        $schema[] = OneTimeCodeInput::make('code')
            ->label('Codice corrente')
            ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                ->label('Usa un codice di recupero')
                ->link()
                ->action(fn (Set $set) => $set('useRecoveryCode', true))
                ->visible(fn (): bool => $isRecoverable && (! $get('useRecoveryCode'))))
            ->validationAttribute('codice corrente')
            ->required(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
            // Coppia vendor (getChallengeFormComponents, parity della review
            // laravel-specialist 03/12/2026, #159 m1): nel percorso recovery il
            // campo TOTP è escluso da dehydration E dalla validazione — un
            // futuro state cast che converte null in '' non farebbe fallire il
            // recupero con "Il codice non è valido".
            ->dehydrated(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
            ->validatedWhenNotDehydrated(false)
            ->rule(function () use ($provider, $user): Closure {
                return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($provider, $user): void {
                    // Secret esplicito dallo stato salvato dell'utente e
                    // anti-replay sempre: nessun secret volatile (#76).
                    if (is_string($value) && $provider->verifyCode($value, $provider->getSecret($user), shouldPreventCodeReuse: true)) {
                        return;
                    }

                    $fail('Il codice non è valido. Riprova.');
                };
            });

        $schema[] = TextInput::make('recoveryCode')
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
            ->visible(fn (Get $get): bool => $isRecoverable && $get('useRecoveryCode'))
            ->live(onBlur: true);

        $action->schema($schema);

        $action->beforeFormValidated(function (HasActions&HasSchemas $livewire) use ($getCodeStatePath, $rateLimitAuthenticationAttempt): void {
            $mountedActionSchemaName = $livewire->getMountedActionSchemaName();

            if ($mountedActionSchemaName === null) {
                throw new LogicException('The mounted email change schema could not be found.');
            }

            $mountedActionSchema = $livewire->getSchema($mountedActionSchemaName);

            if ($mountedActionSchema === null) {
                throw new LogicException('The mounted email change schema could not be found.');
            }

            $rateLimitAuthenticationAttempt($getCodeStatePath($mountedActionSchema));
        });

        return $action;
    }

    private function getMultiFactorSection(): ?Section
    {
        if (! Filament::hasMultiFactorAuthentication()) {
            return null;
        }

        $user = Filament::auth()->user();

        assert($user !== null);

        // Corpo VENDOR replicato 1:1 da
        // EditProfile::getMultiFactorAuthenticationContentComponent()
        // (provider ordinati per stato, Group con statePath per provider):
        // l'unica aggiunta è la descrizione breve richiesta dal titolare.
        return Section::make()
            ->label(__('filament-panels::auth/pages/edit-profile.multi_factor_authentication.label'))
            ->description('Il secondo fattore del tuo accesso, oltre alla casella email.')
            ->compact()
            ->divided()
            ->secondary()
            ->schema(collect(Filament::getMultiFactorAuthenticationProviders())
                ->sortBy(fn (MultiFactorAuthenticationProvider $provider): int => $provider->isEnabled($user) ? 0 : 1)
                ->map(fn (MultiFactorAuthenticationProvider $provider): Component => Group::make($provider->getManagementSchemaComponents())
                    ->statePath($provider->getId()))
                ->all());
    }

    /**
     * @return list<Callout>
     */
    private function pendingEmailChangeCallout(): array
    {
        $user = $this->getUser();

        if (! $user instanceof User) {
            return [];
        }

        $pendingEmail = app(PendingEmailService::class)->pendingEmailFor($user);

        if ($pendingEmail === null) {
            return [];
        }

        return [
            Callout::make()
                ->warning()
                // A tutta larghezza della card: con i campi su due colonne
                // il callout non si restringerebbe a mezza card (#76).
                ->columnSpanFull()
                ->heading('Cambio email in attesa di conferma')
                ->footer(Text::make(sprintf(
                    'È in attesa di conferma un cambio verso %s. Il cambio verrà applicato solo dopo aver confermato il link inviato al nuovo indirizzo; il link scade dopo %d minuti.',
                    $pendingEmail,
                    PendingEmailService::TTL_MINUTES,
                ))),
        ];
    }

    private function requestEmailChange(User $user, string $newEmail): void
    {
        $links = app(PendingEmailService::class)->issueChange($user, $newEmail);

        // Dispatched after the (optional) save transaction commits, so SMTP
        // latency never holds the transaction open. Without an active
        // transaction (the panel default) the callbacks run immediately.
        DB::afterCommit(function () use ($links, $newEmail, $user): void {
            Notification::route('mail', $newEmail)
                ->notify(new EmailChangeConfirmationNotification($links->confirmUrl));

            $user->notify(new EmailChangeNoticeNotification($newEmail, $links->cancelUrl));
        });

        FilamentNotification::make()
            ->success()
            ->title('Link di conferma inviato')
            ->body('Abbiamo inviato un link di conferma al nuovo indirizzo. Il cambio verrà applicato solo dopo la conferma.')
            ->send();
    }
}
