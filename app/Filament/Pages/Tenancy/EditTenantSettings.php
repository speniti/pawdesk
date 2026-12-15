<?php

declare(strict_types=1);

namespace App\Filament\Pages\Tenancy;

use App\Filament\Pages\Tenancy\Schemas\TenantSettingsForm;
use App\Models\Tenant;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Schema;

class EditTenantSettings extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Impostazioni';
    }

    public function form(Schema $schema): Schema
    {
        return TenantSettingsForm::configure($schema);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Impostazioni salvate';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['notification_settings'] ??= [];

        // Le credenziali Mailgun/Vonage non entrano MAI nello stato Livewire
        // (#161, review security s1): la snapshot serializza le proprietà
        // pubbliche e password()/revealable() cambiano solo il rendering —
        // non riempire i path è l'unica via per non far uscire il valore dal
        // server. Il campo è dehydrated(filled): il re-inserimento salva, il
        // blank ripristina dal DB in mutateFormDataBeforeSave.
        foreach (Tenant::NOTIFICATION_CREDENTIAL_KEYS as $credentialKey) {
            unset($data['notification_settings'][$credentialKey]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Lo slug è l'indirizzo del salone: mai input dell'operatore. Il
        // campo è disabled a rendering, ma il vendor (CanBeDisabled) avverte
        // che un client Livewire manipolato può bypassarlo — il guard
        // server-side è la prima linea, stessa disciplina di credenziali e
        // buffer qui sotto (#161/#81).
        unset($data['slug']);

        // Due preservazioni con guard INDIPENDENTI (review laravel-specialist
        // #161 s1): il ripristino credenziali è l'unica cosa che impedisce il
        // wipe delle chiavi al prossimo save e non deve dipendere dalla
        // presenza di settings (oggi garantita dal required() di
        // slot_duration_minutes, domani chissà).
        return $this->preserveHiddenBufferMinutes($this->preserveBlankCredentials($data));
    }

    /**
     * Le credenziali lasciate in bianco ripristinano il valore del DB
     * (#161): il campo non deidra sul blank, quindi l'assenza dalla payload
     * è il segnale "mantieni l'attuale".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function preserveBlankCredentials(array $data): array
    {
        if (! $this->tenant instanceof Tenant) {
            return $data;
        }

        $data['notification_settings'] ??= [];

        foreach (Tenant::NOTIFICATION_CREDENTIAL_KEYS as $credentialKey) {
            if (filled($data['notification_settings'][$credentialKey] ?? null)) {
                continue;
            }

            if (array_key_exists($credentialKey, $this->tenant->notification_settings)) {
                $data['notification_settings'][$credentialKey] = $this->tenant->notification_settings[$credentialKey];
            } else {
                unset($data['notification_settings'][$credentialKey]);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function preserveHiddenBufferMinutes(array $data): array
    {
        // buffer_minutes è nascosto e non deidratato (#81): preserviamo dal DB
        // l'eventuale valore già salvato senza accettare modifiche dal client e
        // senza scrivere null nei tenant che non hanno ancora la chiave. La
        // colonna settings è NOT NULL con default '{}' (create_tenants_table),
        // quindi l'accesso in lettura è sempre un array.
        if (! $this->tenant instanceof Tenant || ! is_array($data['settings'] ?? null)) {
            return $data;
        }

        if (array_key_exists('buffer_minutes', $this->tenant->settings)) {
            $data['settings']['buffer_minutes'] = $this->tenant->settings['buffer_minutes'];
        } else {
            unset($data['settings']['buffer_minutes']);
        }

        return $data;
    }
}
