<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Services\PendingEmailService;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * In a passwordless app the email IS the account identity, so an email
 * change is never applied directly anywhere: the Users resource accepts an
 * email only at creation, and this form just queues a confirmation magic
 * link to the new address (plus a notice to the current one). The change
 * is applied by PendingEmailService only when the link is confirmed.
 */
class Profile extends EditProfile
{
    // La SimplePage del vendor centrerebbe il contenuto su Width::Large
    // (512px): una colonna sottile che spreca metà schermo. 4xl (896px)
    // usa lo spazio senza allungare i campi form fino ai margini delle
    // pagine del pannello (7xl) (#76).
    protected Width|string|null $maxContentWidth = Width::FourExtraLarge;

    private bool $emailChangeRequested = false;

    public function form(Schema $schema): Schema
    {
        // La regola sta dove si agisce: sotto il campo email, non nella
        // descrizione della sezione (che deve solo dire cosa contiene la
        // card) (#76). Il vendor tipa il ritorno come Component: il campo
        // reale è un TextInput (EditProfile::getEmailFormComponent), assert
        // per il narrowing richiesto da phpstan (#76).
        $emailFormComponent = $this->getEmailFormComponent();

        assert($emailFormComponent instanceof TextInput);

        return $schema
            ->components([
                // La pagina legge in DUE TEMPI con silhouette diverse, perché
                // identità e sicurezza hanno pesi diversi: l'identità usa il
                // layout aside (intestazione+descrizione a sinistra, card a
                // destra) — lo stesso idioma "settings" di Impostazioni negozio
                // (TenantSettingsForm) — mentre la sezione MFA vendor sotto
                // resta overline + card compatta a tutta larghezza. L'unità
                // visiva è garantita dal materiale condiviso (card grigia
                // inset: il layout simple del vendor è già un pannello bianco,
                // una card bianca su bianco non esisterebbe visivamente).
                // L'icona utente segnala "questa colonna parla di te": icona
                // solo se porta significato, mai decorazione (#76).
                Section::make('Dati personali')
                    ->description('Il nome e l\'indirizzo email con cui accedi al pannello.')
                    ->icon(Heroicon::OutlinedUser)
                    ->aside()
                    ->secondary()
                    ->columns(2)
                    ->schema([
                        ...$this->pendingEmailChangeCallout(),
                        $this->getNameFormComponent(),
                        $emailFormComponent
                            ->belowContent('Il cambio richiede la conferma tramite link inviato al nuovo indirizzo.'),
                    ]),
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

    protected function getSavedNotification(): ?FilamentNotification
    {
        if ($this->emailChangeRequested) {
            return FilamentNotification::make()
                ->success()
                ->title('Link di conferma inviato')
                ->body('Abbiamo inviato un link di conferma al nuovo indirizzo. Il cambio verrà applicato solo dopo la conferma.');
        }

        return parent::getSavedNotification();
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
        if ($record instanceof User && array_key_exists('email', $data)) {
            $requestedEmail = mb_trim((string) $data['email']);

            // A case-variant of the current address is the same mailbox:
            // treat it as a normal save, not a verification cycle.
            if (Str::lower($requestedEmail) !== Str::lower(mb_trim((string) $record->getAttributeValue('email')))) {
                $this->requestEmailChange($record, $requestedEmail);
            }

            // The identity never changes here: only the confirmed magic
            // link applies an email change.
            unset($data['email']);

            // The form keeps showing the current address: nothing changed yet.
            $this->data['email'] = $record->getAttributeValue('email');
        }

        $record->update($data);

        return $record;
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

        $this->emailChangeRequested = true;
    }
}
