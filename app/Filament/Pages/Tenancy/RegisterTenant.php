<?php

declare(strict_types=1);

namespace App\Filament\Pages\Tenancy;

use App\Models\Tenant;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\RegisterTenant as BaseRegisterTenant;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegisterTenant extends BaseRegisterTenant
{
    public static function canView(): bool
    {
        return Tenant::query()->doesntExist();
    }

    public static function getLabel(): string
    {
        return 'Registra il tuo salone';
    }

    public static function uniqueSlugRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $slug = Str::slug((string) $value);

            if ($slug === '') {
                $fail('Il nome del salone deve contenere almeno una lettera o una cifra.');

                return;
            }

            if (Tenant::query()->where('slug', $slug)->exists()) {
                $fail('Esiste già un salone con questo nome.');
            }
        };
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome del salone')
                    ->required()
                    ->maxLength(255)
                    // Il name finisce nelle email appuntamenti/privacy e nei
                    // subject delle mail di detection admin (#290): il
                    // notRegex è identico a TenantSettingsForm — l'unico
                    // altro ingresso del salone è la registrazione (#317).
                    ->notRegex('/[\r\n]/')
                    ->rule(static fn (): Closure => static::uniqueSlugRule()),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRegistration(array $data): Model
    {
        return DB::transaction(static function () use ($data): Tenant {
            // Re-check inside the transaction to narrow the TOCTOU window (#85).
            // Note: lockForUpdate() enforces row locking on PostgreSQL/MySQL;
            // SQLiteGrammar compiles it to a no-op, where single-writer serialization
            // and the unique index on tenants.slug act as the backstop.
            abort_unless(Tenant::query()->lockForUpdate()->doesntExist(), 404);

            $tenant = Tenant::create($data);

            $tenant->users()->attach(auth()->user());

            return $tenant;
        });
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeRegister(array $data): array
    {
        $data['slug'] = Str::slug($data['name']);
        $data['notification_settings'] ??= [];

        return $data;
    }
}
