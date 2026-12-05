<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth\Schemas;

use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Services\PendingEmailService;
use App\Support\StepUpSchema;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Il cluster "Cambia email" (#159) estratto dal Profilo (#185, modello
 * TenantSettingsForm): la action sul campo email, il callout di
 * richiesta in attesa e la request con i due canali di notifica.
 *
 * La disciplina step-up resta una COPIA dedicata (nota review #160): a
 * differenza delle azioni di igiene (SessionHygieneSchema::withStepUp)
 * questa action PREPENDE i campi propri allo schema della challenge e il
 * limiter tetto è incondizionato ->rateLimit(5) — la challenge è sempre
 * montata qui, non ci sono condizioni di visibilità da rispettare.
 * Unificare le due discipline sarebbe design nuovo, non refactor.
 */
final class EmailChangeSchema
{
    /**
     * La action richiede lo step-up TOTP SOLO con MFA attiva: senza MFA non
     * c'è alcun secondo fattore da richiedere e il flusso resta un click
     * (la verifica di possesso della nuova casella arriva comunque dal link
     * di conferma). La challenge è il builder condiviso (#160): stesse
     * semantiche della creazione/promozione Admin.
     */
    public static function action(?User $user): Action
    {
        if (! $user instanceof User) {
            return Action::make('changeEmail')->hidden();
        }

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
            // dal tetto di 5 (#159). La challenge è sempre montata qui, il
            // cap non ha quindi condizioni di visibilità da rispettare.
            ->rateLimit(5)
            ->modalSubmitAction(fn (Action $submitAction) => $submitAction
                ->label('Invia il link di conferma')
                ->icon(Heroicon::OutlinedPaperAirplane))
            ->action(function (array $data) use ($user): void {
                self::request($user, mb_trim((string) ($data['newEmail'] ?? '')));
            });

        // Lo step-up replica la disciplina della action di disattivazione
        // MFA (#76): codice corrente con anti-replay sul secret salvato,
        // codice di recupero come prova alternativa, rate limit per utente
        // PRIMA della validazione (5 tentativi) (#159) — builder condiviso
        // con le superfici di concessione Admin (#160).
        $challenge = StepUpSchema::challengeForOperatingUser();

        if ($challenge === null) {
            return $action;
        }

        ['provider' => $provider, 'user' => $challengeUser] = $challenge;

        $action->schema([
            ...$schema,
            ...StepUpSchema::make($provider, $challengeUser),
        ]);

        // Il builder usa il campo code del medesimo schema montato: la chiave
        // del limiter resta quella pinnata dai test #159.
        $action->beforeFormValidated(StepUpSchema::rateLimitHook('pawdesk:auth:email_change:rate_limit:'));

        return $action;
    }

    /**
     * @return list<Callout>
     */
    public static function callout(?User $user): array
    {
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

    public static function request(User $user, string $newEmail): void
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
