<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\MagicLinkService;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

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

        return $schema->components(MultiFactorChallenge::make()->getFormComponents($user))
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
            // Utente con MFA attiva: nessuna autenticazione, nessun consumo
            // del token finché la challenge non è superata (#76).
            $this->challengeIdentity = encrypt([
                'userId' => $user->getKey(),
                'userKey' => Filament::getUserScopedAuthIdentifier($user),
                'token' => $this->token,
            ]);

            return;
        }

        $this->completeLogin($user);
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
                            Action::make('submitChallenge')
                                ->label('Accedi')
                                ->action(fn () => $this->submitChallenge()),
                        ])->fullWidth(),
                    ]),
            ]);
        }

        return $schema->components([
            Actions::make([
                Action::make('confirm')
                    ->label("Conferma l'accesso")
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
        return $this->challengeIdentity !== null
            ? 'Ultimo passaggio: conferma con la tua app authenticator.'
            : 'Fai clic sul pulsante per accedere.';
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
            redirect()
                ->to(Filament::getLoginUrl() ?? '/')
                ->with('danger', 'Link non valido o scaduto. Richiedine uno nuovo.');

            // Token invalido: la pagina non deve proseguire il mount né
            // renderizzare la challenge — interrompe qui (#17, #76).
            return;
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
        } catch (ValidationException) {
            // Errori di validazione già mostrati dal form, messaggio neutro.
            $challenge->hitRateLimiter($user);

            if ($challenge->isRateLimited($user)) {
                $this->invalidateChallenge($user);
            }

            return;
        }

        $this->completeLogin($user);
    }

    protected function completeLogin(User $user): void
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

        Filament::auth()->login($user);
        session()->regenerate();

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

        $this->redirect(Filament::getLoginUrl());
    }

    protected function redirectUnknownToken(): void
    {
        $this->resetChallenge();

        Notification::make()
            ->danger()
            ->title('Link non valido o scaduto. Richiedine uno nuovo.')
            ->send();

        $this->redirect(Filament::getLoginUrl());
    }

    protected function resetChallenge(): void
    {
        $this->challengeIdentity = null;
    }
}
