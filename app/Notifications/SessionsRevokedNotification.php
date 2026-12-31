<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\EmailMarkdownSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Detection self-service della disconnessione sessioni (#161): parte verso
 * l'UTENTE STESSO dopo il kill-switch o la revoca singola dal Profilo. Se
 * il dispositivo indicato non è il suo, qualcuno ha il controllo della sua
 * sessione e sta azzerando le altre — la mail è il segnale per reagire.
 */
class SessionsRevokedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $backoff = 60;

    public int $tries = 3;

    public function __construct(
        public readonly int $count,
        public readonly string $device,
    ) {
        // Job post-commit: la revoca (SQL diretto, non transazionale di
        // norma) accoda senza tenere la risposta del Profilo occupata
        // dall'invio SMTP (#183, pattern BaseAppointmentNotification).
        $this->afterCommit();
    }

    public function failed(?Throwable $exception): void
    {
        // Mail di detection non consegnata dopo i retry (#183, review
        // laravel-specialist m1): log esplicito invece del silenzio di
        // failed_jobs — fallimenti continui indicano SMTP rotto.
        Log::error('SessionsRevokedNotification: invio fallito dopo i retry', [
            'exception' => $exception?->getMessage(),
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Il device è la user agent header del client (bytewise arbitraria,
        // costruita a kill-switch/revoca autenticati): l'interpolazione nel
        // body passa per Markdown::parse — sanificazione #290. Il label
        // resta autodichiarato (spoofing intrinseco, pre-esistente).
        $device = EmailMarkdownSanitizer::plain($this->device);

        $sessions = $this->count === 1
            ? '1 sessione è stata disconnessa dal dispositivo: '.$device
            : "{$this->count} sessioni sono state disconnesse dal dispositivo: {$device}";

        return (new MailMessage)
            ->subject('Sessioni disconnesse dal tuo account')
            ->greeting('Ciao!')
            // Con zero sessioni disconnesse (kill-switch sull'unica sessione)
            // la mail parte comunque — è il segnale di detection se l'uso non
            // era dell'utente (review laravel-specialist #161 m1) — ma il
            // testo non deve dire "0 sessioni disconnesse".
            ->line($this->count === 0
                ? "Nessun'altra sessione era attiva, ma la funzione di disconnessione è stata usata dal dispositivo: {$device}."
                : "{$sessions}. Le sessioni disconnesse non possono più accedere al pannello.")
            ->line('Se NON eri tu, qualcuno potrebbe avere il controllo della tua sessione: disattiva gli altri accessi e contatta subito il salone.')
            ->line('Data e ora: '.now()->format('d/m/Y H:i').'.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
