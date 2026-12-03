<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\MfaResetNotification;
use App\Services\PendingEmailService;
use App\Support\SessionRevocation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class MfaReset extends Command
{
    protected $description = 'Azzera la MFA TOTP di un utente dopo verifica umana fuori dalla mailbox';

    protected $signature = 'pawdesk:mfa-reset
        {user : ID o email dell\'utente}
        {--force : Salta la conferma interattiva (per automazione)}
        {--reason= : Motivo da registrare nell\'audit log}
        {--operator= : Nome dell\'operatore che ha eseguito il reset (audit log)}';

    public function handle(): int
    {
        $identifier = (string) $this->argument('user');

        $user = ctype_digit($identifier)
            ? User::find((int) $identifier)
            : User::query()->where('email', $identifier)->first();

        if ($user === null) {
            $this->error('Utente non trovato.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm(
            sprintf('Azzerare la MFA di %s? La verifica umana (fuori dalla mailbox) è già stata completata?', $user->email),
            default: false,
        )) {
            $this->info('Operazione annullata.');

            return self::SUCCESS;
        }

        // Revoca PRIMA del clear del fattore: le due operazioni girano senza
        // transazione (sessions può stare su una connection dedicata) e la
        // direzione del fallimento conta (#159, review laravel-specialist
        // 03/12/2026 m2) — un crash qui dopo la revoca lascia un account
        // protetto da MFA con sessioni morte (negazione di servizio), mentre
        // l'ordine inverso rimuoverebbe il fattore lasciando vivi i cookie
        // potenzialmente rubati (breach).
        SessionRevocation::revokeAllFor($user);

        $user->forceFill([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ])->save();

        Log::info('mfa-reset eseguito', [
            'user_id' => $user->getKey(),
            'email_sha1' => hash('sha1', $user->email),
            'reason' => (string) ($this->option('reason') ?? ''),
            'operator' => $this->option('operator'),
        ]);

        $user->notify(new MfaResetNotification());

        $pendingEmail = app(PendingEmailService::class)->pendingEmailFor($user);

        if (is_string($pendingEmail) && $pendingEmail !== '') {
            Notification::route('mail', $pendingEmail)->notify(new MfaResetNotification());
        }

        $this->info('MFA azzerata. Notifica inviata a tutte le mailbox note.');

        return self::SUCCESS;
    }
}
