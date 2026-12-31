<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\StepUpSchema;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->minLength(2)
                    ->maxLength(255)
                    // Il nome finisce nelle email di detection admin (#160)
                    // interpolate per markdown (#290): newline vietati (#317).
                    ->notRegex('/[\r\n]/'),

                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    // Global uniqueness is intentional: users authenticate once and may belong to multiple tenants
                    ->unique(ignoreRecord: true)
                    // Passwordless app: the email IS the account identity, so it is
                    // set once at creation and never edited here (#71). An
                    // admin-side edit would be an immediate, unverified identity
                    // change — a stolen admin session could silently move any
                    // (cross-tenant) user's identity and inherit their
                    // email_verified_at. Users change their own email through the
                    // verified magic-link flow on the profile page; an
                    // admin-initiated verified flow remains possible as a
                    // follow-up if the capability is ever needed. The disabled
                    // field is also skipped on dehydration, so a crafted edit
                    // payload cannot smuggle a new email into the update.
                    ->disabledOn('edit'),

                Select::make('role')
                    ->label('Ruolo')
                    ->options(UserRole::class)
                    ->default(UserRole::Staff)
                    ->required()
                    // live(): la visibilità dei campi step-up (#160) reagisce
                    // alla scelta del ruolo — senza live() la challenge per
                    // Admin resterebbe nascosta dopo la selezione e il
                    // required colpirebbe un campo invisibile.
                    ->live(),

                // Step-up TOTP (#160): la challenge si monta SOLO quando il
                // ruolo risultante è Admin — in modifica, solo sulla
                // promozione (il record non era già Admin, scelta titolare
                // 04/12/2026). Con MFA assente dall'attore i campi non
                // esistono: l'operazione resta un click e la detection passa
                // dalla notifica AdminGrantedNotification. I campi nascosti
                // non validano né dehydrano (CanBeValidated.php:110): i
                // ruoli Staff non incontrano la challenge e non consumano il
                // tetto del limiter.
                ...(self::stepUpComponents()),
            ]);
    }

    /**
     * @return list<Component>
     */
    private static function stepUpComponents(): array
    {
        $challenge = StepUpSchema::challengeForOperatingUser();

        if ($challenge === null) {
            return [];
        }

        return StepUpSchema::make(
            $challenge['provider'],
            $challenge['user'],
            visible: static function (Get $get, ?Model $record): bool {
                $resultingRole = $get('role');

                $resultingRoleValue = $resultingRole instanceof UserRole ? $resultingRole->value : $resultingRole;

                if ($resultingRoleValue !== UserRole::Admin->value) {
                    return false;
                }

                // Creazione (nessun record): la scelta Admin nel form basta.
                // In modifica: solo la transizione Staff→Admin è una
                // escalation di privilegi — editare un Admin esistente senza
                // cambio ruolo non crea percorsi di persistenza senza MFA.
                return $record === null
                    || ! $record instanceof User
                    || $record->role !== UserRole::Admin;
            },
        );
    }
}
