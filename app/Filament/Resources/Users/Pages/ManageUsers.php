<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Notifications\AdminGrantedNotification;
use App\Notifications\MagicLinkNotification;
use App\Services\MagicLinkService;
use App\Support\StepUpSchema;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ManageUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        // Step-up TOTP (#160): la creazione di un Admin da parte di un attore
        // con MFA attiva richiede il secondo fattore (chiude il percorso di
        // persistenza "nuovo Admin senza MFA + magic link" di una sessione
        // rubata). Senza MFA dall'attore la challenge non esiste e la
        // detection passa dalla notifica agli altri Admin.
        $challenge = StepUpSchema::challengeForOperatingUser();

        $action = CreateAction::make()
            ->createAnother(false)
            ->modalWidth(Width::Small)
            // L'invito passwordless è annunciato prima del salvataggio (#249),
            // con la stessa copy del "Reinvia" della tabella: la mailbox
            // dell'utente riceverà il link appena creato l'account.
            ->modalDescription("Verrà inviato un link di accesso all'indirizzo email dell'utente.")
            ->after(function (User $record): void {
                $record->tenants()->attach(Filament::getTenant());

                $url = app(MagicLinkService::class)->issueLink($record);

                $record->notify(new MagicLinkNotification($url));

                Notification::make()
                    ->success()
                    ->title('Utente creato')
                    ->body("Inviato link di accesso a {$record->email}")
                    ->send();

                if ($record->role === UserRole::Admin) {
                    $actor = Filament::auth()->user();

                    if ($actor instanceof User) {
                        AdminGrantedNotification::dispatch($actor, $record, promotion: false);
                    }
                }
            });

        if ($challenge !== null) {
            $action
                ->beforeFormValidated(StepUpSchema::rateLimitHook('pawdesk:auth:admin_grant:rate_limit:'))
                ->rateLimit(StepUpSchema::rateLimitCap());
        }

        return [$action];
    }
}
