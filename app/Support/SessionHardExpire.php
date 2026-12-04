<?php

declare(strict_types=1);

namespace App\Support;

use Filament\Facades\Filament;

/**
 * Distruttore di sessione condiviso da EnforceSessionLifetime e dalla
 * pagina di step-up (#174): la tripletta logout + invalidate + regenerate —
 * con driver database (obbligatorio in produzione, #159) invalidate() →
 * migrate(true) → destroy() cancella la riga della sessione.
 *
 * Un solo punto di semantica: chi muore, muore allo stesso modo ovunque.
 * Lo store passa dal container (session()), non dalla request: nel contesto
 * Livewire la request corrente non porta lo store (submit della pagina
 * step-up).
 */
final class SessionHardExpire
{
    public static function terminate(): void
    {
        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();
    }
}
