<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\User;
use App\Support\SessionHardExpire;
use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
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
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Rinnovo del cap assoluto di sessione via step-up TOTP (#174).
 *
 * Per le sessioni MFA-privilegiate in quarantena (EnforceSessionLifetime):
 * il codice prova possesso del secondo fattore senza passare dall'email, la
 * verifica rinfresca `auth_started_at` e la sessione prosegue con un nuovo
 * window di 72h. La pagina è una custom route del pannello SENZA
 * authMiddleware (vendor filament routes/web.php): si auto-guarda su ogni
 * richiesta — mount e submit — perché il persistent middleware Livewire
 * copre solo gli update, non i GET pieni.
 *
 * L'input OTP segmentato riprende il pattern di MagicLinkConfirmation
 * (wire:model collaudato: l'entangle del OneTimeCodeInput vendor è rotto su
 * fi-simple-page con Livewire 4.4.10, #76).
 */
class SessionStepUp extends SimplePage
{
    /**
     * Stato dei campi del form: stessa meccanica del Login vendor
     * (public ?array $data + statePath('data')).
     */
    public ?array $data = [];

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([
                EmbeddedSchema::make('form'),
            ])
                ->id('form')
                ->livewireSubmitHandler('submit')
                ->footer([
                    Actions::make([
                        // Bottone che SOTTOMETTE il form (wire:submit): l'
                        // entangle del campo OTP è deferred, le cifre si
                        // sincronizzano nel commit del submit (#76).
                        Action::make('submit')
                            ->label('Rinnova la sessione')
                            ->submit('submit'),
                    ])->fullWidth(),
                ]),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $user = $this->stepUpUser();

        if ($user === null) {
            return $schema->components([]);
        }

        // Stessa disciplina di MagicLinkConfirmation: visibilità e required
        // leggono la PROPRIETÀ Livewire ($this->data), non $get.
        $recoveryMode = fn (): bool => (bool) ($this->data['app']['useRecoveryCode'] ?? false);

        $codeIsBlank = fn (): bool => collect($this->data['app']['digits'] ?? [])->every(
            fn (mixed $digit): bool => blank($digit),
        );

        $digitField = function (int $index) use ($user): TextInput {
            // maxLength(1) su OGNI cifra (review security-engineer 03/12/2026,
            // m1): un client autenticato potrebbe sincronizzare stringhe
            // arbitrarie nei digits 1-5 via update Livewire — nessun impatto
            // auth (il codice assemblato deve comunque coincidere col TOTP),
            // ma la regola server-side è indurimento gratis.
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
                    'class' => 'text-center text-lg font-mono',
                    // Solo apici singoli JS: gli attributi extra non vengono
                    // escapati dal vendor (#76).
                    'x-on:input' => 'const code = $el.value.replace(/\\D/g, \'\').slice(0, 6); if (code.length > 1) { code.split(\'\').forEach((char, position) => { const input = document.getElementById(\'otp-digit-\' + position); if (input) { input.value = char; input.dispatchEvent(new Event(\'input\', { bubbles: true })); } }); document.getElementById(\'otp-digit-\' + (code.length - 1))?.focus(); } else if ($el.value) { document.getElementById(\'otp-digit-\' + (Number($el.dataset.index) + 1))?.focus(); }',
                    'x-on:keydown.backspace' => 'if (! $el.value) document.getElementById(\'otp-digit-\' + (Number($el.dataset.index) - 1))?.focus()',
                ]);

            if ($index === 0) {
                $digit = $digit
                    ->required(fn (): bool => blank($this->data['app']['recoveryCode'] ?? null))
                    ->rule(function () use ($user): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                            // Il codice viene verificato SOLO se il secret
                            // corrente dell'utente coincide ancora con l'hash
                            // legato al privilegio in sessione: il ri-registro
                            // dell'authenticator a sessione aperta non rinnova
                            // mai la quarantena (#174).
                            if (! $this->secretMatchesPrivilege($user)) {
                                $fail('Il codice non è valido. Riprova.');

                                return;
                            }

                            $code = implode('', array_map(
                                fn (mixed $digit): string => (string) ($digit ?? ''),
                                (array) ($this->data['app']['digits'] ?? []),
                            ));

                            if (
                                $code !== ''
                                && $this->stepUpProvider()->verifyCode($code, $this->stepUpProvider()->getSecret($user), shouldPreventCodeReuse: true)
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
                    Text::make('Codice della tua app authenticator')
                        ->size(TextSize::Small)
                        ->weight(FontWeight::Medium),
                    Grid::make(6)
                        ->schema(collect(range(0, 5))->map(fn (int $index): TextInput => $digitField($index))->all())
                        ->extraAttributes(['class' => 'otp-code-grid max-w-72'])
                        ->columnSpan('full'),
                    Actions::make([
                        Action::make('useRecoveryCode')
                            ->label('Usa un codice di recupero')
                            ->link()
                            ->action(fn () => $this->data['app']['useRecoveryCode'] = true)
                            ->visible(fn (): bool => $this->stepUpProvider()->isRecoverable() && (! $recoveryMode())),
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

                                if (! $this->secretMatchesPrivilege($user)) {
                                    $fail('Codice di recupero non valido.');

                                    return;
                                }

                                if (is_string($value) && $this->stepUpProvider()->verifyRecoveryCode($value, $user)) {
                                    return;
                                }

                                $fail('Codice di recupero non valido.');
                            };
                        })
                        ->visible(fn (): bool => $this->stepUpProvider()->isRecoverable() && $recoveryMode())
                        ->live(onBlur: true),
                ])
                ->columnSpan('full'),
        ])
            ->statePath('data');
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'Rinnova la sessione';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Ultimo passaggio: conferma con la tua app authenticator.';
    }

    public function getTitle(): string|Htmlable
    {
        return 'Rinnova la sessione';
    }

    public function mount(): void
    {
        if (! $this->guardQuarantine()) {
            return;
        }
    }

    public function submit(): void
    {
        // Guardie ripetute su ogni submit: il componente Livewire NON si
        // ri-monta tra gli update, quindi le condizioni di mount possono
        // essere cambiate nel frattempo (TTL scaduto, ri-registro MFA da
        // altra sessione) (#174).
        if (! $this->guardQuarantine()) {
            return;
        }

        $user = $this->stepUpUser();

        // Fail-closed (review security-engineer 03/12/2026, m2): un utente
        // HasAppAuthentication non-User con hash coincidente supererebbe
        // guardQuarantine ma monterebbe un form VUOTO — validate() passerebbe
        // trivialmente e il rinnovo avverrebbe senza codice. Irraggiungibile
        // oggi (unico guard App\Models\User), ma il ramo non deve restare
        // fail-open se un domani il guard cambia.
        if ($user === null) {
            $this->hardExpireToLogin();

            return;
        }

        // Rate limiter del pattern #159, per utente, prima della validazione:
        // all'esaurimento hard-expire IMMEDIATO — la quarantena non attende
        // il TTL quando i tentativi smettono di essere onesti.
        $rateLimitKey = 'pawdesk:auth:session_step_up:rate_limit:'.Filament::getUserScopedAuthIdentifier($user);

        if (RateLimiter::tooManyAttempts($rateLimitKey, maxAttempts: 5)) {
            $this->hardExpireToLogin();

            return;
        }

        $formSchema = $this->getSchema('form');

        if ($formSchema === null) {
            // Configurazione rotta (schema assente): fail-closed con feedback
            // esplicito (pattern MagicLinkConfirmation #76).
            $this->hardExpireToLogin();

            return;
        }

        // Decay esplicito 60s (review security-engineer 03/12/2026, I3): il
        // default è lo stesso valore, ma un attacker paziente (~1 tentativo
        // ogni 61s) NON deve dipendere da un default upstream.
        RateLimiter::hit($rateLimitKey, 60);

        try {
            $formSchema->validate();
        } catch (ValidationException $exception) {
            // RE-THROW obbligatorio: Livewire mette gli errori nel bag e
            // ri-renderizza il form con i messaggi sotto i campi (#76).
            throw $exception;
        }

        // Verifica superata: nuovo window di 72h dalla verifica (non dal
        // login), quarantena terminata, ritorno al lavoro in corso.
        session()->put([
            EnforceSessionLifetime::STARTED_AT_KEY => now()->timestamp,
        ]);
        session()->forget(EnforceSessionLifetime::QUARANTINED_AT_KEY);

        $this->redirect(redirect()->intended(Filament::getUrl())->getTargetUrl());
    }

    /**
     * Guardie della quarantena per mount e submit: utente presente, stamp
     * valido, TTL in corso, privilegio MFA ancora legato al secret corrente.
     * Ritorna false quando la risposta è già stata decisa (redirect).
     */
    private function guardQuarantine(): bool
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            redirect()->to(Filament::getLoginUrl() ?? '/');

            return false;
        }

        $quarantinedAt = session()->get(EnforceSessionLifetime::QUARANTINED_AT_KEY);

        if ($quarantinedAt === null) {
            // Sessione autenticata ma NON in quarantena: la pagina è fuori
            // dal proprio flusso — al pannello.
            redirect()->to(Filament::getUrl());

            return false;
        }

        if (
            ! is_int($quarantinedAt)
            || $quarantinedAt <= 0
            || $quarantinedAt > (now()->timestamp + EnforceSessionLifetime::MAX_CLOCK_SKEW_SECONDS)
            || (now()->timestamp - $quarantinedAt) >= EnforceSessionLifetime::QUARANTINE_TTL_SECONDS
            || ! $this->secretMatchesPrivilege($user)
        ) {
            // Stamp malformato (fail-closed), TTL scaduto o privilegio perso
            // (ri-registro/disattivazione MFA da altra sessione): hard-expire
            // — i GET pieni di questa route non passano dal middleware, la
            // guardia è QUI (#174).
            $this->hardExpireToLogin();

            return false;
        }

        return true;
    }

    /**
     * Termina la sessione (riga inclusa, driver database) e rimanda al login
     * con il banner di scadenza.
     */
    private function hardExpireToLogin(): void
    {
        SessionHardExpire::terminate();

        redirect()
            ->to(Filament::getLoginUrl() ?? '/')
            ->with('danger', "La tua sessione è scaduta. Effettua nuovamente l'accesso.");
    }

    /**
     * Il secret MFA corrente dell'utente deve coincidere con l'hash legato
     * al privilegio scritto in sessione al login: è lo stesso binding del
     * middleware, verificato QUI per i flussi che il persistent middleware
     * non copre (GET pieni di questa route, window tra mount e submit).
     */
    private function secretMatchesPrivilege(Authenticatable $user): bool
    {
        $currentSecret = $user instanceof HasAppAuthentication
            ? $user->getAppAuthenticationSecret()
            : null;

        $verifiedSecretHash = session()->get(EnforceSessionLifetime::MFA_SECRET_HASH_KEY);

        return session()->get(EnforceSessionLifetime::MFA_VERIFIED_KEY) === true
            && is_string($currentSecret)
            && $currentSecret !== ''
            && is_string($verifiedSecretHash)
            && hash_equals($verifiedSecretHash, hash('sha256', $currentSecret));
    }

    private function stepUpProvider(): PawDeskAppAuthentication
    {
        // Stessa guardia LOUD di MagicLinkConfirmation: il provider deve
        // essere quello registrato sul pannello (recoverable()).
        $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;

        if (! $provider instanceof PawDeskAppAuthentication) {
            throw new LogicException('Il provider MFA "app" non è registrato sul pannello: impossibile proseguire lo step-up.');
        }

        return $provider;
    }

    private function stepUpUser(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }
}
