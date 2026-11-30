<?php

declare(strict_types=1);

namespace App\Filament\Auth\MultiFactor;

use App\Filament\Auth\MultiFactor\Actions\DisableAppAuthenticationAction;
use App\Filament\Auth\MultiFactor\Actions\RegenerateAppAuthenticationRecoveryCodesAction;
use App\Filament\Auth\MultiFactor\Actions\SetUpAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;

/**
 * Provider TOTP di PawDesk: unica sottoclasse del provider vendor, con le
 * action ricostruite in app-space (App\Filament\Auth\MultiFactor\Actions\*)
 * perché quelle del vendor richiedono una password che in questa app
 * passwordless non esiste (#76).
 *
 * Punti di estensione usati: getActions() e getManagementSchemaComponents(),
 * entrambi pubblici nel vendor e chiamati dalla UI (la pagina profilo
 * raccoglie schema e action da sola). Verificato contro Filament 5.10–5.12;
 * a ogni upgrade Filament rileggere questo file e le action app-space
 * (vedi checklist nella spec #76).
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

    /**
     * Override della card di gestione MFA nel profilo. Struttura vendor
     * replicata (Filament 5.12, AppAuthentication::getManagementSchemaComponents:
     * component Actions con etichetta, badge di stato in afterLabel e testo
     * sotto le action) con due deviazioni di design (#76):
     * - il testo sotto le action è consapevole dello stato: senza MFA è
     *   l'empty state opt-in (cosa cambia attivandola, senza allarmismi),
     *   con MFA ricorda come funziona il secondo fattore (chiavi di
     *   traduzione below_content / below_content_inactive);
     * - il badge "Attiva" porta l'icona scudo, quello inattivo resta
     *   neutro: uno stato che non è un errore non porta un'icona d'allarme.
     * A ogni upgrade Filament confrontare col corpo vendor.
     *
     * @return array<\Filament\Schemas\Components\Component | \Filament\Actions\Action | \Filament\Actions\ActionGroup>
     */
    public function getManagementSchemaComponents(): array
    {
        $user = Filament::auth()->user();

        // Stessa guardia null-safe di getActions(): nel profilo l'utente è
        // sempre autenticato, ma il provider è API pubblica.
        $isActive = fn (): bool => $user !== null && $this->isEnabled($user);

        return [
            Actions::make($this->getActions())
                ->label((string) __('filament-panels::auth/multi-factor/app/provider.management_schema.actions.label'))
                ->belowContent(fn (): string => $isActive()
                    ? (string) __('filament-panels::auth/multi-factor/app/provider.management_schema.actions.below_content')
                    : (string) __('filament-panels::auth/multi-factor/app/provider.management_schema.actions.below_content_inactive'))
                ->afterLabel(fn (): Text => $isActive()
                    ? Text::make((string) __('filament-panels::auth/multi-factor/app/provider.management_schema.actions.messages.enabled'))
                        ->badge()
                        ->color('success')
                        ->icon(Heroicon::OutlinedShieldCheck)
                    : Text::make((string) __('filament-panels::auth/multi-factor/app/provider.management_schema.actions.messages.disabled'))
                        ->badge()),
        ];
    }
}
