<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth\Schemas;

use App\Models\User;
use App\Notifications\SessionsRevokedNotification;
use App\Support\DeviceLabel;
use App\Support\SessionRevocation;
use App\Support\StepUpSchema;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * La sezione igiene delle sessioni (#161) estratta dal Profilo (#185,
 * modello TenantSettingsForm): elenco dei dispositivi attivi (user agent +
 * ultimo utilizzo), kill-switch "disconnetti tutti gli altri" in fondo alla
 * card e revoca singola per riga. La sessione corrente compare come
 * "Questo dispositivo" senza azione: il logout esiste già nel menu utente.
 *
 * L'utente arriva come parametro esplicito (passaggio esplicito #185):
 * l'unica dipendenza dal page era $this->getUser(); le azioni risolvono
 * comunque l'utente DENTRO i closure (review laravel-specialist #161 s4).
 */
final class SessionHygieneSchema
{
    public static function section(?User $user): Section
    {
        return Section::make()
            ->label('Dispositivi e sessioni')
            ->description('Le sessioni attive sul tuo account. Disconnetti quelle che non riconosci.')
            ->compact()
            ->divided()
            ->secondary()
            ->schema(self::rows($user))
            ->footerActions([self::disconnectOtherDevicesAction($user)]);
    }

    private static function currentDevice(): string
    {
        // La mail di revoca condivide l'etichetta leggibile del pannello
        // (#251): il fallback del parser tronca a 120 come il vecchio
        // mb_substr, quindi il bound resta lo stesso.
        return DeviceLabel::fromUserAgent((string) request()->userAgent());
    }

    /**
     * Il kill-switch (#161): con MFA attiva richiede il fattore (builder
     * #160), senza resta una conferma. La sessione corrente è sempre
     * preservata (revokeOthersFor), le altre muoiono e l'utente riceve la
     * mail di detection — se non era lui a disconnettere, è il segnale di
     * una sessione rubata.
     */
    private static function disconnectOtherDevicesAction(?User $user): Action
    {
        $action = Action::make('disconnectOtherDevices')
            ->label('Disconnetti tutti gli altri dispositivi')
            ->color('danger')
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->modalHeading('Disconnetti gli altri dispositivi')
            ->modalDescription(fn (): string => sprintf(
                'Verranno disconnesse %d sessioni. Questa sessione non viene toccata.',
                self::otherSessionsCount($user),
            ))
            ->action(function (): void {
                // Risoluzione DENTRO il closure (review laravel-specialist
                // #161 s4): lo schema è ricostruito per request, ma un unico
                // stile con la revoca singola evita due seminative.
                $user = Filament::auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                $count = self::otherSessionsCount($user);

                SessionRevocation::revokeOthersFor($user);

                $user->notify(new SessionsRevokedNotification($count, self::currentDevice()));

                FilamentNotification::make()
                    ->success()
                    ->title('Dispositivi disconnessi')
                    ->body('Le altre sessioni sono state disconnesse.')
                    ->send();
            });

        return self::withStepUp($action);
    }

    private static function otherSessionsCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        $ids = array_column(SessionRevocation::activeSessionsFor($user), 'id');

        $currentId = session()->getId();

        $hasCurrentRow = $currentId !== '' && in_array($currentId, $ids, true);

        return count($ids) - ($hasCurrentRow ? 1 : 0);
    }

    private static function revokeSessionAction(): Action
    {
        $action = Action::make('revokeSession')
            ->label('Revoca')
            ->color('danger')
            ->icon(Heroicon::OutlinedTrash)
            ->modalHeading('Revoca sessione')
            ->modalDescription('La sessione verrà disconnessa dal pannello.')
            ->modalSubmitActionLabel('Revoca sessione')
            ->action(function (array $arguments): void {
                $user = Filament::auth()->user();

                if (! $user instanceof User || ! is_string($arguments['session'] ?? null)) {
                    return;
                }

                $deleted = SessionRevocation::revokeOneByHashFor($user, $arguments['session']);

                if ($deleted === 0) {
                    return;
                }

                $user->notify(new SessionsRevokedNotification($deleted, self::currentDevice()));

                FilamentNotification::make()
                    ->success()
                    ->title('Sessione revocata')
                    ->body('La sessione è stata disconnessa.')
                    ->send();
            });

        return self::withStepUp($action);
    }

    /**
     * @return list<Component>
     */
    private static function rows(?User $user): array
    {
        if (! $user instanceof User) {
            return [];
        }

        $currentSessionId = session()->getId();

        $sessions = SessionRevocation::activeSessionsFor($user);

        if ($sessions === []) {
            return [Placeholder::make('Nessuna sessione registrata')->content(new HtmlString('Nessun dispositivo attivo oltre a questo.'))];
        }

        return array_map(function (object $session) use ($currentSessionId): TextEntry {
            $isCurrent = $session->id === $currentSessionId;

            $lastActive = Carbon::createFromTimestamp((int) $session->last_activity)->locale('it')->diffForHumans();

            // Il surrogato sha256 sostituisce l'id nel markup (#161, review
            // security s2): col driver database l'id È il cookie di sessione,
            // non deve finire in wire:key né negli argomenti action.
            $surrogate = SessionRevocation::surrogateFor((string) $session->id);

            $entry = TextEntry::make('session-'.$surrogate)
                // Etichetta leggibile invece della stringa user agent grezza
                // (#251); l'agente completo resta disponibile nel tooltip
                // per i casi in cui serve il dettaglio.
                ->state(DeviceLabel::fromUserAgent((string) $session->user_agent))
                ->tooltip((string) $session->user_agent)
                ->label($isCurrent ? 'Questo dispositivo' : 'Dispositivo')
                ->hint($lastActive)
                ->columnSpanFull();

            return $isCurrent
                ? $entry
                : $entry->suffixAction(self::revokeSessionAction()->arguments(['session' => $surrogate]));
        }, $sessions);
    }

    /**
     * Le azioni di igiene condividono la disciplina dello step-up: con MFA
     * attiva portano la challenge del builder #160 (sempre visibile in
     * modal) e i due canali limiter sulla chiave comune — è lo stesso
     * privilegio, chi gestisce una superficie gestisce l'altra. La challenge
     * è SEMPRE quella dell'utente operante (challengeForOperatingUser):
     * nessun parametro utente esterno, perché un chiamante potrebbe credere
     * che la challenge verifichi un altro utente (review security #161 s3).
     */
    private static function withStepUp(Action $action): Action
    {
        $challenge = StepUpSchema::challengeForOperatingUser();

        if ($challenge === null) {
            return $action;
        }

        ['provider' => $provider, 'user' => $challengeUser] = $challenge;

        $action->schema(StepUpSchema::make($provider, $challengeUser));

        $action->beforeFormValidated(StepUpSchema::rateLimitHook('pawdesk:auth:session_disconnect:rate_limit:'));
        $action->rateLimit(StepUpSchema::rateLimitCap());

        return $action;
    }
}
