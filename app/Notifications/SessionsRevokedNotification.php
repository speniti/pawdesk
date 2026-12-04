<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Detection self-service della disconnessione sessioni (#161): parte verso
 * l'UTENTE STESSO dopo il kill-switch o la revoca singola dal Profilo. Se
 * il dispositivo indicato non è il suo, qualcuno ha il controllo della sua
 * sessione e sta azzerando le altre — la mail è il segnale per reagire.
 */
class SessionsRevokedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly int $count,
        private readonly string $device,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $sessions = $this->count === 1 ? '1 sessione è stata disconnessa' : "{$this->count} sessioni sono state disconnesse";

        return (new MailMessage)
            ->subject('Sessioni disconnesse dal tuo account')
            ->greeting('Ciao!')
            ->line("{$sessions} dal dispositivo: {$this->device}.")
            ->line('Le sessioni disconnesse non possono più accedere al pannello.')
            ->line('Se NON eri tu, qualcuno potrebbe avere il controllo della tua sessione: disattiva gli altri accessi e contatta subito il salone.')
            ->line('Data e ora: '.now()->format('d/m/Y H:i').'.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
