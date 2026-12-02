<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MfaResetNotification extends Notification
{
    use Queueable;

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('La MFA del tuo account PawDesk è stata azzerata')
            ->greeting('Ciao!')
            ->line("L'autenticazione a due fattori del tuo account è stata disattivata da un operatore dopo verifica umana.")
            ->line('Se NON eri tu a richiederla, rispondi subito a questa email e attiva nuovamente la MFA dal tuo profilo.')
            ->line('Per sicurezza riattiva l\'autenticazione a due fattori il prima possibile.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
