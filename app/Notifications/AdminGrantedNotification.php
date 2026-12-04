<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Detection asincrona della concessione di privilegi Admin (#160):
 * notifica email a tutti gli Admin del salone TRANNE l'attore (scelta
 * titolare 04/12/2026) su ogni creazione o promozione — anche quando
 * l'attore non ha MFA e lo step-up non era richiedibile. Se la sessione
 * dell'attore è rubata, gli ALTRI Admin vedono l'operazione.
 */
class AdminGrantedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly User $actor,
        private readonly User $target,
        private readonly Tenant $tenant,
        private readonly bool $promotion,
    ) {}

    /**
     * Punto di dispatch unico per le due superfici (CreateAction e
     * EditAction della risorsa Utenti): calcola i destinatari nel salone
     * corrente e invia DOPO il commit dell'azione (Filament avvia una
     * transazione per ogni action) — la latenza SMTP non tiene aperta la
     * transazione (#159 parity).
     */
    public static function dispatch(User $actor, User $target, bool $promotion): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return;
        }

        DB::afterCommit(function () use ($actor, $target, $promotion, $tenant): void {
            // Il ruolo è una colonna dell'utente: gli Admin del salone sono
            // gli utenti ruolo Admin attaccati al tenant. Il nuovo/promosso
            // Admin riceve la copia (non è l'attore); gli Admin di ALTRI
            // saloni no.
            $recipients = $tenant->users()
                ->where('role', UserRole::Admin->value)
                ->whereKeyNot($actor->getKey())
                ->get();

            foreach ($recipients as $recipient) {
                if ($recipient instanceof User) {
                    $recipient->notify(new self($actor, $target, $tenant, $promotion));
                }
            }
        });
    }

    public function toMail(object $notifiable): MailMessage
    {
        $tenantName = $this->tenant->name;

        $message = (new MailMessage)
            ->subject($this->promotion
                ? "Promozione ad Admin nel salone {$tenantName}"
                : "Nuovo Admin nel salone {$tenantName}")
            ->greeting('Ciao!')
            ->line($this->promotion
                ? "{$this->actor->name} ({$this->actor->email}) ha promosso {$this->target->email} ad Admin del salone {$tenantName}."
                : "{$this->actor->name} ({$this->actor->email}) ha creato un nuovo account Admin ({$this->target->email}) nel salone {$tenantName}.")
            ->line('Gli account Admin possono gestire utenti, fatturato e impostazioni del salone.');

        return $message
            ->line('Se NON riconosci questa operazione, revoca subito l\'accesso dell\'utente dalla sezione Utenti e avvisa gli altri Admin.')
            ->line('Data e ora: '.now()->format('d/m/Y H:i').'.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
