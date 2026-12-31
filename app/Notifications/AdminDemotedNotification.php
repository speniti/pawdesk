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
 * Detection della REVOCA del ruolo Admin (#160, review security
 * 04/12/2026 s1): la demozione Admin→Staff non è un'escalation (nessuno
 * step-up richiesto) ma non deve essere nemmeno silenziosa — un attaccante
 * con la sessione Admin rubata può prima demuovere tutti gli altri Admin
 * acceccando il canale AdminGrantedNotification e poi creare il proprio
 * Admin senza che nessuno venga avvisato. La notifica va a tutti gli Admin
 * del salone TRANNE l'attore: il demosso, ora Staff, ne è naturalmente
 * escluso dalla stessa query.
 */
class AdminDemotedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $backoff = 60;

    public int $tries = 3;

    public function __construct(
        private readonly User $actor,
        private readonly User $target,
        private readonly Tenant $tenant,
    ) {
        // Stessa disciplina di AdminGrantedNotification: job post-commit,
        // latenza SMTP fuori dalla risposta dell'attore (#183).
        $this->afterCommit();
    }

    /**
     * Stessa disciplina di AdminGrantedNotification::dispatch: destinatari
     * nel salone corrente, accodamento con semantica transazionale interamente
     * nella notifica (#183).
     */
    public static function dispatch(User $actor, User $target): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return;
        }

        // Il ruolo è una colonna globale dell'utente: l'appartenenza al
        // salone passa dalla pivot.
        $recipients = User::query()
            ->adminsExcluding($actor)
            ->whereHas('tenants', fn (Builder $query) => $query->whereKey($tenant->getKey()))
            ->get();

        foreach ($recipients as $recipient) {
            $recipient->notify(new self($actor, $target, $tenant));
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Mail di detection non consegnata dopo i retry (#183, review
        // laravel-specialist m1): log esplicito invece del silenzio di
        // failed_jobs — fallimenti continui indicano SMTP rotto.
        Log::error('AdminDemotedNotification: invio fallito dopo i retry', [
            'exception' => $exception?->getMessage(),
            'target' => $this->target->email,
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $tenantName = $this->tenant->name;

        // Stessa disciplina di AdminGrantedNotification: body via
        // Markdown::parse → sanificazione #290 sul solo body.
        $actorName = EmailMarkdownSanitizer::plain($this->actor->name);
        $actorEmail = EmailMarkdownSanitizer::plain($this->actor->email);
        $targetEmail = EmailMarkdownSanitizer::plain($this->target->email);
        $tenantBodyName = EmailMarkdownSanitizer::plain($tenantName);

        return (new MailMessage)
            ->subject("Revoca ruolo Admin nel salone {$tenantName}")
            ->greeting('Ciao!')
            ->line("{$actorName} ({$actorEmail}) ha revocato il ruolo Admin a {$targetEmail} nel salone {$tenantBodyName}.")
            ->line("L'account {$targetEmail} mantiene l'accesso al salone come Operatore.")
            ->line('Se NON riconosci questa operazione, avvisa subito gli altri Admin e verifica gli accessi del salone.')
            ->line('Data e ora: '.now()->format('d/m/Y H:i').'.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
