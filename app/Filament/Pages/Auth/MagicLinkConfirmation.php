<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\User;
use App\Services\MagicLinkService;
use Closure;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use SensitiveParameter;

class MagicLinkConfirmation extends SimplePage
{
    /**
     * Identità dell'utente in challenge, cifrata e inalterabile dal client
     * (pattern userUndertakingMultiFactorAuthentication del vendor, copiato in
     * casa): contiene userId, userKey per il confronto hash_equals e il token
     * magic link da consumare solo a verifica passata (#76).
     */
    #[Locked]
    public ?string $challengeIdentity = null;

    /**
     * Stato dei campi della challengeForm: stessa meccanica del Login vendor
     * (public ?array $data + statePath('data')), è la radice pubblica Livewire
     * su cui i campi embedded si legano (wire:model).
     */
    public ?array $data = [];

    public string $token;

    public function challengeForm(Schema $schema): Schema
    {
        $user = $this->challengeUser();

        if ($user === null) {
            return $schema->components([]);
        }

        // Visibilità e required leggono la PROPRIETÀ Livewire ($this->data)
        // e non $get: le chiavi fantasma (useRecoveryCode non è un campo) e
        // i campi nascosti NON vengono idratati nello stato schema — $get
        // non li vedrebbe mai, né nei test né nel browser (debug 30/11/2026:
        // schema state {"app":{"code":null}} con useRecoveryCode impostato).
        $recoveryMode = fn (): bool => (bool) ($this->data['app']['useRecoveryCode'] ?? false);

        // Campo segmentato APP-SPACE (1 input per cifra, look richiesto dal
        // titolare). STORIA completa: il OneTimeCodeInput vendor ha il look
        // identico ma il suo canale entangle è ROTTO su questa pagina con
        // Livewire 4.4.10 — deferred E live: commit sul componente giusto
        // (fi-simple-page), nessun errore JS, Alpine aggiornato, eppure
        // $wire.data non riceve mai il valore (strumentato nel browser
        // 30/11–01/12/2026 con hook('commit') e $data dell'Alpine scope).
        // wire:model è l'unico canale collaudato qui. Le cifre vivono in
        // data.app.digits.0..5; la verifica del codice COMPLETO è attaccata
        // alla prima cifra. Candidato a segnalazione upstream Filament (#76).
        $codeIsBlank = fn (): bool => collect($this->data['app']['digits'] ?? [])->every(
            fn (mixed $digit): bool => blank($digit),
        );

        // Avanzamento automatico: una cifra digitata porta il focus alla
        // casella successiva; backspace su una casella vuota torna alla
        // precedente; un valore multi-carattere (paste, autofill OTP del
        // browser) si distribuisce su tutte le sei — stesso contratto del
        // componente vendor. Distribuzione via Event('input') così il
        // wire:model sincronizza OGNI casella con il canale collaudato.
        // Gli id deterministici evitano selettori DOM fragili.
        $digitField = function (int $index) use ($user): TextInput {
            // maxLength(1) su OGNI cifra (#184, parity con SessionStepUp):
            // questa pagina è PRE-AUTH — un client col solo token può
            // sincronizzare stringhe arbitrarie nei digits 1-5 via update
            // Livewire. Nessun impatto auth (il codice assemblato deve
            // comunque coincidere col TOTP), ma la regola server-side è
            // indurimento gratis. Compatibile col paste: il handler Alpine
            // distribuisce già una cifra per cella via JS (non toccato da
            // maxLength).
            $digit = TextInput::make("digits.{$index}")
                ->validationAttribute('codice di verifica')
                ->hiddenLabel()
                ->autofocus($index === 0)
                ->maxLength(1)
                ->extraInputAttributes([
                    'id' => 'otp-digit-'.$index,
                    'data-index' => (string) $index,
                    'inputmode' => 'numeric',
                    'autocomplete' => $index === 0 ? 'one-time-code' : 'off',
                    'aria-label' => 'Codice della tua app authenticator, cifra '.($index + 1).' di 6',
                    'class' => 'text-center text-lg font-mono p-0 h-11',
                    // Gli handler Alpine usano SOLO apici singoli JS: gli
                    // attributi extra non vengono escapati dal vendor e un
                    // doppiapice chiuderebbe l'attributo HTML (debug
                    // 01/12/2026: JS leakage nel DOM, #76).
                    'x-on:input' => 'const code = $el.value.replace(/\\D/g, \'\').slice(0, 6); if (code.length > 1) { code.split(\'\').forEach((char, position) => { const input = document.getElementById(\'otp-digit-\' + position); if (input) { input.value = char; input.dispatchEvent(new Event(\'input\', { bubbles: true })); } }); document.getElementById(\'otp-digit-\' + (code.length - 1))?.focus(); } else if ($el.value) { document.getElementById(\'otp-digit-\' + (Number($el.dataset.index) + 1))?.focus(); }; const otpForm = $el.closest(\'form\'); if (otpForm) { clearTimeout(window.__otpAutoSubmitT); window.__otpAutoSubmitT = setTimeout(() => { const all = [0,1,2,3,4,5].every(i => (document.getElementById(\'otp-digit-\' + i) || {}).value); if (! all) { delete otpForm.dataset.otpAutoSubmitted; return; } if (otpForm.dataset.otpAutoSubmitted) return; otpForm.dataset.otpAutoSubmitted = \'1\'; otpForm.requestSubmit(); }, 60); }',
                    'x-on:keydown.backspace' => 'if (! $el.value) document.getElementById(\'otp-digit-\' + (Number($el.dataset.index) - 1))?.focus()',
                ]);

            if ($index === 0) {
                $digit = $digit
                    ->required(fn (): bool => blank($this->data['app']['recoveryCode'] ?? null))
                    ->rule(function () use ($user): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                            $code = implode('', array_map(
                                fn (mixed $digit): string => (string) ($digit ?? ''),
                                (array) ($this->data['app']['digits'] ?? []),
                            ));

                            if (
                                $code !== ''
                                && $this->challengeProvider()->verifyCode($code, $this->challengeProvider()->getSecret($user), shouldPreventCodeReuse: true)
                            ) {
                                return;
                            }

                            $fail('Il codice non è valido. Riprova.');
                        };
                    });
            }

            return $digit;
        };

        return $schema->components([
            Group::make()
                ->statePath('app')
                ->schema([
                    // Label visibile del campo segmentato: i sei TextInput non
                    // hanno label propria, l'accessibilità passa dagli
                    // aria-label per cifra (identico al gruppo vendor) (#76).
                    Text::make('Codice della tua app authenticator')
                        ->size(TextSize::Small)
                        ->weight(FontWeight::Medium),
                    Grid::make(6)
                        ->schema(collect(range(0, 5))->map(fn (int $index): TextInput => $digitField($index))->all())
                        ->extraAttributes(['class' => 'otp-code-grid max-w-90'])
                        ->columnSpan('full'),
                    Actions::make([
                        // Toggle del modo recovery: mutation diretta del data
                        // Livewire invece di Set — il link vive in Actions e
                        // non in belowContent di un campo (nessun vincolo di
                        // larghezza sotto la prima casella) (#76).
                        Action::make('useRecoveryCode')
                            ->label('Usa un codice di recupero')
                            ->link()
                            ->action(fn () => $this->data['app']['useRecoveryCode'] = true)
                            ->visible(fn (): bool => $this->challengeProvider()->isRecoverable() && (! $recoveryMode())),
                    ]),
                    TextInput::make('recoveryCode')
                        ->label('Oppure, inserisci un codice di recupero')
                        ->validationAttribute('codice di recupero')
                        ->autocomplete('off')
                        ->required(fn (): bool => $codeIsBlank())
                        ->rule(function () use ($user): Closure {
                            return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                                if (blank($value)) {
                                    return;
                                }

                                if (is_string($value) && $this->challengeProvider()->verifyRecoveryCode($value, $user)) {
                                    return;
                                }

                                $fail('Codice di recupero non valido.');
                            };
                        })
                        ->visible(fn (): bool => $this->challengeProvider()->isRecoverable() && $recoveryMode())
                        ->live(onBlur: true),
                ])
                ->columnSpan('full'),
        ])
            ->statePath('data');
    }

    /**
     * Identità della challenge risolta con il confronto vendor hash_equals:
     * la proprietà è cifrata e Locked, ma il userKey viene comunque verificato
     * contro l'utente ricaricato dal DB. Il token nell'identità è riverificato
     * contro il token della pagina: un'identità (pur valida per utente e userKey)
     * portante un token estraneo non deve poter completare QUESTA challenge
     * né consumare il token reale — fail-closed su redirectUnknownToken (#76).
     */
    public function challengeUser(): ?User
    {
        if ($this->challengeIdentity === null) {
            return null;
        }

        $data = decrypt($this->challengeIdentity);
        $user = User::find($data['userId'] ?? null);

        if (
            $user === null
            || ! hash_equals((string) Filament::getUserScopedAuthIdentifier($user), (string) ($data['userKey'] ?? ''))
            || ! hash_equals((string) ($data['token'] ?? ''), (string) $this->token)
        ) {
            return null;
        }

        return $user;
    }

    public function confirm(): void
    {
        $user = app(MagicLinkService::class)->resolve($this->token);

        if ($user === null) {
            $this->redirectUnknownToken();

            return;
        }

        if (MultiFactorChallenge::make()->getFirstEnabledProvider($user) !== null) {
            // Ramo DIFENSIVO, irraggiungibile dal flusso corrente: il mount()
            // imposta già la challenge per gli utenti MFA, quindi il bottone
            // confirm non esiste nel loro DOM. Resta come rete di sicurezza
            // — se mai tornasse raggiungibile, cadrebbe nel bug morph
            // documentato in mount() (review laravel-specialist 30/11/2026).
            // Nessuna autenticazione, nessun consumo del token finché la
            // challenge non è superata (#76).
            $this->challengeIdentity = encrypt([
                'userId' => $user->getKey(),
                'userKey' => Filament::getUserScopedAuthIdentifier($user),
                'token' => $this->token,
            ]);

            return;
        }

        $this->completeLogin($user, mfaVerified: false);
    }

    public function content(Schema $schema): Schema
    {
        // Struttura identica al Login vendor: Form::make è un Component e va
        // wrappato in $schema->components([...]); il footer porta l'action di
        // submit (il brief ritornava Form::make direttamente, tipo errato).
        if ($this->challengeIdentity !== null) {
            return $schema->components([
                Form::make([
                    EmbeddedSchema::make('challengeForm'),
                ])
                    ->id('challengeForm')
                    ->livewireSubmitHandler('submitChallenge')
                    ->footer([
                        Actions::make([
                            // Il bottone SOTTOMETTE il form (wire:submit →
                            // submitChallenge): l'entangle del campo OTP è
                            // DEFERRED — le cifre si sincronizzano col server
                            // solo nel commit del submit. Cablarlo come action
                            // (mountAction) inviava la richiesta con lo stato
                            // vuoto → "required" silenzioso, click morto nel
                            // browser (#76, riprodotto e strumentato).
                            Action::make('submitChallenge')
                                ->label('Accedi')
                                ->submit('submitChallenge'),
                        ])->fullWidth(),
                    ]),
            ]);
        }

        return $schema->components([
            Actions::make([
                Action::make('confirm')
                    ->label('Accedi')
                    ->action(fn () => $this->confirm()),
            ])->fullWidth(),
        ]);
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->challengeIdentity !== null
            ? 'Verifica in due passaggi'
            : "Conferma l'accesso";
    }

    public function getSubheading(): string|Htmlable|null
    {
        // Ramo conferma senza subheading: un solo elemento d'azione
        // auto-esplicativo, l'istruzione era rumore (design review #76).
        return $this->challengeIdentity !== null
            ? 'Ultimo passaggio: conferma con la tua app authenticator.'
            : null;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->challengeIdentity !== null
            ? 'Verifica in due passaggi'
            : "Conferma l'accesso";
    }

    public function mount(string $token): void
    {
        $this->token = $token;

        if (! app(MagicLinkService::class)->isValid($token)) {
            // Flash di sessione, NON notifica Filament: fuori da Livewire le
            // notifiche passano dalla NotificationMailbox e non sopravvivono
            // al redirect della pagina piena. È il mount della Login a fare
            // da ponte — legge il flash e lo mostra come notifica (design
            // review #76).
            redirect()
                ->to(Filament::getLoginUrl() ?? '/')
                ->with('danger', 'Link non valido o scaduto. Richiedine uno nuovo.');

            // Token invalido: la pagina non deve proseguire il mount né
            // renderizzare la challenge — interrompe qui (#17, #76).
            return;
        }

        // Semplificazione flusso (#76): per gli utenti MFA la challenge È la
        // prima pagina — niente click "Conferma" e nessuna transizione
        // in-place (il morph Livewire non regge il cambio di struttura del
        // content() e lascia il contenuto vecchio: bug riprodotto in browser
        // e visto dal titolare). Il token resta non consumato finché il
        // codice non è valido. Il pulsante di conferma sopravvive solo per
        // chi NON ha MFA: lì il consume+login deve stare dietro a un click
        // esplicito per non bruciare il link con i preview-scanner delle
        // caselle email.
        $user = app(MagicLinkService::class)->resolve($this->token);

        if ($user !== null && MultiFactorChallenge::make()->getFirstEnabledProvider($user) !== null) {
            $this->challengeIdentity = encrypt([
                'userId' => $user->getKey(),
                'userKey' => Filament::getUserScopedAuthIdentifier($user),
                'token' => $this->token,
            ]);
        }
    }

    public function submitChallenge(): void
    {
        $user = $this->challengeUser();

        if ($user === null) {
            $this->redirectUnknownToken();

            return;
        }

        $challenge = MultiFactorChallenge::make();

        if ($challenge->isRateLimited($user)) {
            $this->invalidateChallenge($user);

            return;
        }

        // Accesso allo schema via getSchema() (idioma delle action app-space):
        // identico alla proprietà magica $this->challengeForm del Login vendor
        // (__get risolve lo stesso nome), ma tipizzato per phpstan. Se null la
        // configurazione è rotta: nessuna validazione, nessun login.
        $challengeSchema = $this->getSchema('challengeForm');

        if ($challengeSchema === null) {
            // Configurazione rotta (schema assente): il comportamento resta
            // fail-closed ma con feedback esplicito, non un ritorno silenzioso
            // che appare come un click morto (#14, #76).
            $this->redirectUnknownToken();

            return;
        }

        try {
            $challengeSchema->validate();
        } catch (ValidationException $exception) {
            // Errori di validazione già mostrati dal form, messaggio neutro.
            $challenge->hitRateLimiter($user);

            if ($challenge->isRateLimited($user)) {
                $this->invalidateChallenge($user);

                return;
            }

            // RE-THROW obbligatorio: Livewire intercetta l'eccezione
            // rilanciata, mette gli errori nel bag e ri-renderizza il form
            // con i messaggi sotto i campi. Inghiottirla rendeva il
            // fallimento SILENZIOSO: submit col codice errato non mostrava
            // nulla nel browser (debug 01/12/2026 — difetto latente dal T8:
            // il percorso errato non era mai stato verificato nel browser
            // reale) (#76).
            throw $exception;
        }

        $this->completeLogin($user, mfaVerified: true);
    }

    protected function completeLogin(User $user, bool $mfaVerified = false): void
    {
        $consumed = app(MagicLinkService::class)->consume($this->token);

        if ($consumed === null || $consumed->isNot($user)) {
            $this->redirectUnknownToken();

            return;
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $this->resetChallenge();

        // Secret letto dal modello FRESH consumato dal token, non dal $user
        // pre-consume: l'hash in sessione deve legare il privilegio 72h al
        // secret corrente del DB (review laravel-specialist 02/12/2026).
        $mfaSecret = $mfaVerified ? $consumed->getAppAuthenticationSecret() : null;

        Filament::auth()->login($user);
        session()->regenerate();
        session()->put([
            EnforceSessionLifetime::STARTED_AT_KEY => now()->timestamp,
            EnforceSessionLifetime::MFA_VERIFIED_KEY => $mfaVerified,
            EnforceSessionLifetime::MFA_SECRET_HASH_KEY => is_string($mfaSecret) && $mfaSecret !== ''
                ? hash('sha256', $mfaSecret)
                : null,
        ]);

        /** @var RedirectResponse $response */
        $response = app(LoginResponse::class)->toResponse(request());

        $this->redirect($response->getTargetUrl());
    }

    protected function invalidateChallenge(User $user): void
    {
        $this->resetChallenge();

        Log::warning('mfa challenge rate limit esaurito', [
            'email_sha1' => hash('sha1', $user->email),
        ]);

        Notification::make()
            ->danger()
            ->title('Troppi tentativi. Richiedi un nuovo link per continuare.')
            ->send();

        redirect()
            ->to(Filament::getLoginUrl() ?? '/')
            ->with('danger', 'Troppi tentativi. Richiedi un nuovo link per continuare.');
    }

    protected function redirectUnknownToken(): void
    {
        $this->resetChallenge();

        Notification::make()
            ->danger()
            ->title('Link non valido o scaduto. Richiedine uno nuovo.')
            ->send();

        // Doppio canale, stesso pattern del mount(): la notifica Filament è
        // un browser-event che muore se il redirect della pagina piena
        // distrugge il DOM prima che il JS sia caricato; il flash di
        // sessione sopravvive sempre ed è renderizzato dal ponte
        // Login::getSubheading() (review laravel-specialist 30/11/2026, #76).
        redirect()
            ->to(Filament::getLoginUrl() ?? '/')
            ->with('danger', 'Link non valido o scaduto. Richiedine uno nuovo.');
    }

    protected function resetChallenge(): void
    {
        $this->challengeIdentity = null;
    }

    private function challengeProvider(): PawDeskAppAuthentication
    {
        // Il provider registrato sul pannello (con recoverable()): un'istanza
        // fresca ::make() avrebbe isRecoverable=false di default e le closure
        // di visibilità del campo recovery lo nasconderebbero per sempre
        // (debug 30/11/2026: data corretto, visible false).
        //
        // Guard LOUD invece dell'accesso ['app'] diretto: se il provider
        // sparisse dalla config con una identity viva, un 500 da undefined
        // key direbbe meno di questa eccezione. Nota per la fase 2 (Appendix
        // A): qui si fa challenge SOLO del provider "app" — se arriverà un
        // secondo provider (es. Email, spec §4) questa pagina va ridisegnata
        // sull'API generica MultiFactorChallenge prima di tutto (review
        // laravel-specialist 30/11/2026, #76).
        $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;

        if (! $provider instanceof PawDeskAppAuthentication) {
            throw new LogicException('Il provider MFA "app" non è registrato sul pannello: impossibile proseguire la challenge.');
        }

        return $provider;
    }
}
