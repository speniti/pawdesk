<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Tenant;
use App\Models\User;
use App\Support\EmailMarkdownSanitizer;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Detection della concessione di privilegi Admin (#160): notifica email a
 * tutti gli Admin del salone TRANNE l'attore (scelta titolare 04/12/2026)
 * su ogni creazione o promozione — anche quando l'attore non ha MFA e lo
 * step-up non era richiedibile. Se la sessione dell'attore è rubata, gli
 * ALTRI Admin vedono l'operazione.
 */
class AdminGrantedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $backoff = 60;

    public int $tries = 3;

    public function __construct(
        private readonly User $actor,
        private readonly User $target,
        private readonly Tenant $tenant,
        private readonly bool $promotion,
    ) {
        // Il job entra in coda solo dopo il commit: un rollback dell'action
        // non lascia notifiche orfane e la latenza SMTP non cade sulla
        // risposta dell'attore (#183, pattern BaseAppointmentNotification).
        $this->afterCommit();
    }

    /**
     * Punto di dispatch unico per le due superfici (CreateAction e
     * EditAction della risorsa Utenti): calcola i destinatari nel salone
     * corrente e accoda. La semantica transazionale è interamente nella
     * notifica (afterCommit nel costruttore) — nessun wrapper DB::afterCommit
     * qui: il job parte post-commit anche se un domani le azioni diventano
     * transazionali (#159 parity, #183).
     */
    public static function dispatch(User $actor, User $target, bool $promotion): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return;
        }

        // Il nuovo/promosso Admin riceve la copia (non è l'attore); gli
        // Admin di ALTRI saloni no. Il ruolo è una colonna globale
        // dell'utente: l'appartenenza al salone passa dalla pivot.
        $recipients = User::query()
            ->adminsExcluding($actor)
            ->whereHas('tenants', fn (Builder $query) => $query->whereKey($tenant->getKey()))
            ->get();

        foreach ($recipients as $recipient) {
            $recipient->notify(new self($actor, $target, $tenant, $promotion));
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Mail di detection non consegnata dopo i retry (#183, review
        // laravel-specialist m1): log esplicito invece del silenzio di
        // failed_jobs — fallimenti continui indicano SMTP rotto.
        Log::error('AdminGrantedNotification: invio fallito dopo i retry', [
            'exception' => $exception?->getMessage(),
            'target' => $this->target->email,
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $tenantName = $this->tenant->name;

        // Le line del body passano per Markdown::parse: nomi ed email
        // (input utente) sono neutralizzati — #290. Il subject non passa
        // per il parser markdown.
        $actorName = EmailMarkdownSanitizer::plain($this->actor->name);
        $actorEmail = EmailMarkdownSanitizer::plain($this->actor->email);
        $targetEmail = EmailMarkdownSanitizer::plain($this->target->email);
        $tenantBodyName = EmailMarkdownSanitizer::plain($tenantName);

        return (new MailMessage)
            ->subject($this->promotion
                ? "Promozione ad Admin nel salone {$tenantName}"
                : "Nuovo Admin nel salone {$tenantName}")
            ->greeting('Ciao!')
            ->line($this->promotion
                ? "{$actorName} ({$actorEmail}) ha promosso {$targetEmail} ad Admin del salone {$tenantBodyName}."
                : "{$actorName} ({$actorEmail}) ha creato un nuovo account Admin ({$targetEmail}) nel salone {$tenantBodyName}.")
            ->line('Gli account Admin possono gestire utenti, fatturato e impostazioni del salone.')
            ->line('Se NON riconosci questa operazione, revoca subito l\'accesso dell\'utente dalla sezione Utenti e avvisa gli altri Admin.')
            ->line('Data e ora: '.now()->format('d/m/Y H:i').'.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
