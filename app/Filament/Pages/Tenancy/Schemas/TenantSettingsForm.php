<?php

declare(strict_types=1);

namespace App\Filament\Pages\Tenancy\Schemas;

use App\Enums\InpsMode;
use App\Filament\Pages\Tenancy\Schemas\Components\OpeningHoursDaySection;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class TenantSettingsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dati del salone')
                    ->description("L'identità del salone nell'app.")
                    ->aside()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome del salone')
                            ->required()
                            ->maxLength(255)
                            // Finisce nei body email appuntamenti/privacy
                            // e nei subject delle mail di detection admin
                            // (#290): newline vietati (#317).
                            ->notRegex('/[\r\n]/'),

                        // L'URL del salone (/{slug}) non è mai input
                        // dell'operatore: il campo è disabilitato in rendering
                        // (non deidra) e il guard server-side è in
                        // EditTenantSettings::mutateFormDataBeforeSave — il
                        // vendor avverte che un client manipolato può
                        // bypassare i disabled (#251).
                        TextInput::make('slug')
                            ->label('Identificativo URL')
                            ->disabled()
                            ->helperText("Identifica il salone nell'indirizzo di PawDesk: non è modificabile."),
                    ])
                    ->columns(1),

                Section::make('Orari di apertura')
                    ->description('Definisci gli orari di apertura per ogni giorno della settimana. Lascia vuoto per i giorni di chiusura.')
                    ->aside()
                    ->schema(
                        collect(self::dayLabels())
                            ->map(fn (string $label, string $key): Section => OpeningHoursDaySection::make($key, $label))
                            ->values()
                            ->all()
                    )
                    ->columns(1)
                    ->collapsible(),

                Section::make('Configurazione slot')
                    ->description('Imposta la durata degli slot di prenotazione.')
                    ->aside()
                    ->schema([
                        TextInput::make('settings.slot_duration_minutes')
                            ->label('Durata slot (minuti)')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(480)
                            ->default(30)
                            ->suffix('min'),

                        // Dormiente finché non introduciamo la validazione overlap (#81):
                        // nascosto in UI e non deidratato (nessuna mutazione dal client);
                        // l'eventuale valore già presente in DB viene preservato lato
                        // server da EditTenantSettings::mutateFormDataBeforeSave().
                        TextInput::make('settings.buffer_minutes')
                            ->label('Buffer tra appuntamenti (minuti)')
                            ->hidden()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(120)
                            ->suffix('min'),
                    ])
                    ->columns(1),

                Section::make('Fiscalità (regime forfettario)')
                    ->description('Parametri per la stima di imposte e contributi nella pagina Fatturato e tasse.')
                    ->aside()
                    ->schema([
                        TextInput::make('settings.tax_coefficient')
                            ->label('Coefficiente di redditività (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            // `default()` never applies here: this form is always
                            // filled with existing tenant data, so hydrate the
                            // fallback explicitly (78% = ATECO 96.09 toelettatura).
                            ->formatStateUsing(fn ($state): float => filled($state) ? (float) $state : 78.0)
                            ->suffix('%'),

                        TextInput::make('settings.tax_rate')
                            ->label('Aliquota imposta sostitutiva (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->formatStateUsing(fn ($state): float => filled($state) ? (float) $state : 15.0)
                            ->suffix('%')
                            ->helperText('15% ordinaria, 5% per nuove attività nei primi 5 anni.'),

                        Select::make('settings.inps_mode')
                            ->label('Regime contributivo INPS')
                            ->options(InpsMode::class)
                            ->placeholder('Seleziona il regime')
                            ->live(),

                        TextInput::make('settings.inps_fixed_amount')
                            ->label('Contributi fissi annui (€)')
                            ->numeric()
                            ->minValue(0)
                            ->suffix('€')
                            ->visible(fn (Get $get): bool => self::inpsModeIs($get, InpsMode::Fixed))
                            ->required(fn (Get $get): bool => self::inpsModeIs($get, InpsMode::Fixed)),

                        TextInput::make('settings.inps_percentage')
                            ->label('Aliquota INPS (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step(0.01)
                            ->suffix('%')
                            ->visible(fn (Get $get): bool => self::inpsModeIs($get, InpsMode::Percentage))
                            ->required(fn (Get $get): bool => self::inpsModeIs($get, InpsMode::Percentage)),
                    ])
                    ->columns(1)
                    ->collapsible(),

                Section::make('Email (Mailgun)')
                    // Lo stato vive nella description perché percepibile anche
                    // a sezione COLLAPSED (iterazione titolare 05/12/2026,
                    // consultazione ui-designer): il campo vuoto non
                    // distingueva "non configurato" da "configurato ma nascosto
                    // per sicurezza".
                    ->description(fn (): string => 'Configura le credenziali per l\'invio di email tramite Mailgun. '.(self::credentialIsConfigured('mailgun_api_key') ? 'Credenziali configurate.' : 'Da configurare.'))
                    ->aside()
                    ->schema([
                        self::credentialKeyInput(
                            statePath: 'notification_settings.mailgun_api_key',
                            credentialKey: 'mailgun_api_key',
                            label: 'API Key',
                            hintConfigured: 'Configurata: lascia vuoto per mantenere il valore attuale.',
                            hintUnconfigured: 'Non configurata: compila per attivare l\'invio.',
                            resetActionName: 'resetMailgunApiKey',
                            resetCredentialLabel: 'API Key Mailgun',
                            resetConsequence: 'l\'invio di email tramite Mailgun smetterà di funzionare',
                        ),

                        TextInput::make('notification_settings.mailgun_domain')
                            ->label('Dominio')
                            ->maxLength(255),

                        Select::make('notification_settings.mailgun_region')
                            ->label('Regione Mailgun')
                            ->options([
                                'us' => 'Stati Uniti',
                                'eu' => 'Europa',
                            ])
                            ->default('us')
                            ->selectablePlaceholder(false),

                        TextInput::make('notification_settings.mail_from_address')
                            ->label('Indirizzo mittente')
                            ->email()
                            ->maxLength(255),

                        TextInput::make('notification_settings.mail_from_name')
                            ->label('Nome mittente')
                            ->maxLength(255),
                    ])
                    ->columns(1)
                    ->collapsible()
                    ->collapsed(),

                Section::make('Dati del titolare del trattamento')
                    ->description('Questi dati compaiono nell\'informativa sulla privacy inviata ai clienti, come richiesto dall\'art. 13 del Regolamento UE 2016/679 (GDPR).')
                    ->aside()
                    ->schema([
                        TextInput::make('settings.privacy_business_name')
                            ->label('Ragione sociale')
                            ->maxLength(255),

                        TextInput::make('settings.privacy_owner_name')
                            ->label('Titolare / Legale rappresentativo')
                            ->maxLength(255),

                        TextInput::make('settings.privacy_vat_number')
                            ->label('Partita IVA')
                            ->maxLength(20),

                        TextInput::make('settings.privacy_business_address')
                            ->label('Sede legale')
                            ->maxLength(255),

                        TextInput::make('settings.privacy_contact_email')
                            ->label('Email contatto privacy')
                            ->email()
                            ->maxLength(255),

                        TextInput::make('settings.privacy_contact_phone')
                            ->label('Telefono')
                            ->tel()
                            ->maxLength(30),
                    ])
                    ->columns(1)
                    ->collapsible()
                    ->collapsed(),

                Section::make('SMS (Vonage)')
                    ->description(fn (): string => 'Configura le credenziali per l\'invio di SMS tramite Vonage. '.(self::credentialIsConfigured('vonage_api_key') && self::credentialIsConfigured('vonage_api_secret') ? 'Credenziali configurate.' : 'Da configurare.'))
                    ->aside()
                    ->schema([
                        self::credentialKeyInput(
                            statePath: 'notification_settings.vonage_api_key',
                            credentialKey: 'vonage_api_key',
                            label: 'API Key',
                            hintConfigured: 'Configurata: lascia vuoto per mantenere il valore attuale.',
                            hintUnconfigured: 'Non configurata: compila per attivare l\'invio.',
                            resetActionName: 'resetVonageApiKey',
                            resetCredentialLabel: 'API Key Vonage',
                            resetConsequence: 'l\'invio di SMS tramite Vonage smetterà di funzionare',
                        ),

                        self::credentialKeyInput(
                            statePath: 'notification_settings.vonage_api_secret',
                            credentialKey: 'vonage_api_secret',
                            label: 'API Secret',
                            hintConfigured: 'Configurato: lascia vuoto per mantenere il valore attuale.',
                            hintUnconfigured: 'Non configurato: compila per attivare l\'invio.',
                            resetActionName: 'resetVonageApiSecret',
                            resetCredentialLabel: 'API Secret Vonage',
                            resetConsequence: 'l\'invio di SMS tramite Vonage smetterà di funzionare',
                        ),

                        TextInput::make('notification_settings.vonage_sms_sender_id')
                            ->label('Mittente SMS')
                            ->requiredWith('notification_settings.vonage_api_key')
                            ->maxLength(11)
                            ->helperText('Mittente visualizzato dal cliente: 11 caratteri max, es. PawDesk.'),
                    ])
                    ->columns(1)
                    ->collapsible()
                    ->collapsed(),
            ]);
    }

    /**
     * Lo stato della credenziale è letto dal RECORD del salone
     * (Filament::getTenant), non dallo stato del campo: l'indicatore non
     * deve accendersi mentre l'utente digita — mentirebbe finché il save
     * non riesce (iterazione ui-designer #161, approvata dal titolare
     * 05/12/2026).
     */
    private static function credentialIsConfigured(string $key): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && filled($tenant->notification_settings[$key] ?? null);
    }

    /**
     * Il campo credenziale con i tre strati dell'iterazione ux #161 (chiave
     * mascherata e MAI idratata — review security s1; indicatore che legge
     * il RECORD DB e non si accende mentre si digita; reset contestuale
     * solo quando c'è qualcosa da rimuovere).
     */
    private static function credentialKeyInput(
        string $statePath,
        string $credentialKey,
        string $label,
        string $hintConfigured,
        string $hintUnconfigured,
        string $resetActionName,
        string $resetCredentialLabel,
        string $resetConsequence,
    ): TextInput {
        $input = TextInput::make($statePath)
            ->label($label)
            ->password()
            // Niente lente reveal (#161): il valore in chiaro riduce il danno
            // in lettura di una sessione rubata. Il valore ESISTENTE non è
            // mai idratato nello stato Livewire (la snapshot serializza le
            // proprietà pubbliche): il blank non deidra e il save ripristina
            // dal DB (EditTenantSettings, pattern buffer_minutes #81).
            ->dehydrated(fn (mixed $state): bool => filled($state))
            ->maxLength(255)
            // L'indicatore legge il RECORD DB, non lo stato del campo: non si
            // accende mentre si digita — mentirebbe finché il save non
            // riesce. Il campo resta vuoto anche da configurato: è onesto.
            // PREFIX (richiesta titolare 05/12/2026): lo stato a sinistra si
            // riconosce prima della lettura; il cestino resta suffix.
            ->prefixIcon(fn (): Heroicon => self::credentialIsConfigured($credentialKey) ? Heroicon::OutlinedCheckBadge : Heroicon::OutlinedKey)
            ->prefixIconColor(fn (): string => self::credentialIsConfigured($credentialKey) ? 'success' : 'gray')
            ->hint(fn (): string => self::credentialIsConfigured($credentialKey)
                ? $hintConfigured
                : $hintUnconfigured);

        // Il reset è filtrato da visible() (rivalutata a OGNI render) e non
        // da una costruzione condizionale: le suffix actions cachate al boot
        // sopravvivrebbero al re-render successivo il reset — il cestino
        // appena usato resterebbe nel markup finché la pagina non venisse
        // ricaricata, mentre hint e description (closure di render) già
        // mostrano lo stato nuovo. Il pipeline Livewire, per contro, sembra
        // la stessa rivalutazione alla call: un wire:call contraffatto su
        // credenziale assente abortisce prima del body (verificato E2E).
        $input->suffixAction(self::resetCredentialAction(
            $resetActionName,
            $credentialKey,
            $resetCredentialLabel,
            $resetConsequence,
        ));

        return $input;
    }

    /** @return array<string, string> */
    private static function dayLabels(): array
    {
        return [
            'monday' => 'Lunedì',
            'tuesday' => 'Martedì',
            'wednesday' => 'Mercoledì',
            'thursday' => 'Giovedì',
            'friday' => 'Venerdì',
            'saturday' => 'Sabato',
            'sunday' => 'Domenica',
        ];
    }

    /**
     * The select state hydrates to an InpsMode instance, but Livewire requests
     * may still carry the raw string value: normalize both before comparing.
     */
    private static function inpsModeIs(Get $get, InpsMode $mode): bool
    {
        $state = $get('settings.inps_mode');

        $state = $state instanceof InpsMode
            ? $state
            : InpsMode::tryFrom((string) $state);

        return $state === $mode;
    }

    /**
     * Reset contestuale al campo (suffixAction, non footer di sezione: in
     * Vonage le credenziali sono due e l'affordance deve distinguere quale
     * si rimuove). Conferma obbligatoria con la conseguenza esplicita;
     * server-side il modello rilegge il DB — se un altro admin ha già
     * rimosso la credenziale, notifica "già rimossa" invece di scrivere
     * stato stale.
     */
    private static function resetCredentialAction(
        string $actionName,
        string $credentialKey,
        string $credentialLabel,
        string $consequence,
    ): Action {
        return Action::make($actionName)
            ->label("Rimuovi {$credentialLabel} salvata")
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading("Rimuovere la {$credentialLabel}?")
            ->modalDescription("Rimuovendo la credenziale salvata, {$consequence}. Dovrai reinserirla per riattivarlo.")
            ->modalSubmitActionLabel('Rimuovi')
            ->visible(fn (): bool => self::credentialIsConfigured($credentialKey))
            ->action(function () use ($credentialKey, $credentialLabel): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Tenant) {
                    return;
                }

                if (! $tenant->removeNotificationCredential($credentialKey)) {
                    // Reset concorrente: il pipeline Livewire ha già
                    // rivalutato visible() alla mount/call e rifiutato; questa
                    // seconda linea copre il corpo se mai raggiunto da un
                    // refactor futuro.
                    Notification::make()
                        ->warning()
                        ->title('Credenziale già rimossa')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Credenziale rimossa')
                    ->body("La {$credentialLabel} è stata rimossa dal salone.")
                    ->send();
            });
    }
}
