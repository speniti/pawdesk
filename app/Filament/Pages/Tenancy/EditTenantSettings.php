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

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! is_array($data['settings'] ?? null) || ! $this->tenant instanceof Tenant) {
            return $data;
        }

        // buffer_minutes è nascosto e non deidratato (#81): preserviamo dal DB
        // l'eventuale valore già salvato senza accettare modifiche dal client e
        // senza scrivere null nei tenant che non hanno ancora la chiave. La
        // colonna settings è NOT NULL con default '{}' (create_tenants_table),
        // quindi l'accesso in lettura è sempre un array.
        if (array_key_exists('buffer_minutes', $this->tenant->settings)) {
            $data['settings']['buffer_minutes'] = $this->tenant->settings['buffer_minutes'];
        } else {
            unset($data['settings']['buffer_minutes']);
        }

        return $data;
    }
}
