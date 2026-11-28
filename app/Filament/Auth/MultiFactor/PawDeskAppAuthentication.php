<?php

declare(strict_types=1);

namespace App\Filament\Auth\MultiFactor;

use App\Filament\Auth\MultiFactor\Actions\DisableAppAuthenticationAction;
use App\Filament\Auth\MultiFactor\Actions\RegenerateAppAuthenticationRecoveryCodesAction;
use App\Filament\Auth\MultiFactor\Actions\SetUpAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;

/**
 * Provider TOTP di PawDesk: unica sottoclasse del provider vendor, con le
 * action ricostruite in app-space (App\Filament\Auth\MultiFactor\Actions\*)
 * perché quelle del vendor richiedono una password che in questa app
 * passwordless non esiste (#76).
 *
 * Punto di estensione usato: solo getActions(), pubblico nel vendor e chiamato
 * via late static binding da getManagementSchemaComponents() — tutta la UI
 * vendor (profilo, pagina setup-required) raccoglie queste action da sola.
 * Verificato contro Filament 5.10–5.12; a ogni upgrade Filament rileggere
 * questo file e le action app-space (vedi checklist nella spec #76).
 */
final class PawDeskAppAuthentication extends AppAuthentication
{
    /**
     * @return array<\Filament\Actions\Action>
     */
    public function getActions(): array
    {
        $user = Filament::auth()->user();

        return [
            SetUpAppAuthenticationAction::make($this)
                ->hidden(fn (): bool => $user !== null && $this->isEnabled($user)),
            RegenerateAppAuthenticationRecoveryCodesAction::make($this)
                ->visible(fn (): bool => $user !== null && $this->isEnabled($user) && $this->isRecoverable() && $this->canRegenerateRecoveryCodes()),
            DisableAppAuthenticationAction::make($this)
                ->visible(fn (): bool => $user !== null && $this->isEnabled($user)),
        ];
    }
}
