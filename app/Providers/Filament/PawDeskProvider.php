<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\MultiFactor\PawDeskAppAuthentication;
use App\Filament\Pages\Auth\EmailChangeCancellation;
use App\Filament\Pages\Auth\EmailChangeConfirmation;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\MagicLinkConfirmation;
use App\Filament\Pages\Auth\Profile;
use App\Filament\Pages\Auth\RegisterFirstAdmin;
use App\Filament\Pages\Auth\SessionStepUp;
use App\Filament\Pages\PublicArea\PrivacyPolicy;
use App\Filament\Pages\Tenancy\EditTenantSettings;
use App\Filament\Pages\Tenancy\RegisterTenant;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Models\Tenant;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PawDeskProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('pawdesk')
            ->default()
            ->viteTheme('resources/css/filament/pawdesk/theme.css')
            // Closure: l'asset va risolto a runtime, non alla registrazione
            // del panel (asset() a boot userebbe l'URL della request in corso).
            ->favicon(fn (): string => asset('favicon.svg'))
            // Safari/WebKit non renderizza l'SVG nel ->favicon() (lo usa solo
            // come mask-icon per le tab pinnate) e iOS richiede un PNG per la
            // home screen (#195): fallback PNG generati dallo stesso SVG.
            // Chrome/Firefox/Edge continuano a preferire il rel="icon" SVG.
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): string => '<link rel="alternate icon" type="image/png" sizes="32x32" href="'.asset('favicon-32.png').'" />'
                    .'<link rel="apple-touch-icon" href="'.asset('apple-touch-icon.png').'" />',
            )
            ->login(Login::class)
            ->registration(RegisterFirstAdmin::class)
            ->profile(Profile::class)
            ->multiFactorAuthentication(
                // codeWindow(1): la finestra vendor ±8 accetta 17 timestep
                // validi — con il limiter a 5 tentativi/minuto, una sessione
                // MFA rubata (tetto assoluto 72h, #158) lascia un margine di
                // brute force ~31% sullo step-up. ±1 (3 timestep, tolleranza
                // di clock ±30s) scende a ~6% e copre challenge di login e
                // action MFA, che condividono questa istanza
                // (review security-engineer 03/12/2026, #159 M1).
                PawDeskAppAuthentication::make()
                    ->recoverable()
                    ->brandName('PawDesk')
                    ->codeWindow(1),
                isRequired: false,
            )
            ->colors([
                'primary' => Color::Amber,
                'pink' => Color::Pink,
            ])
            ->tenant(Tenant::class, slugAttribute: 'slug')
            ->tenantRegistration(RegisterTenant::class)
            ->tenantProfile(EditTenantSettings::class)
            ->routes(function (Panel $panel) {
                return [
                    Route::get('/auth/magic-link/{token}', MagicLinkConfirmation::class)
                        ->name('auth.magic-link.verify')
                        ->middleware('throttle:10,1'),
                    // Step-up TOTP per il rinnovo del cap assoluto in
                    // quarantena (#174): custom route senza authMiddleware —
                    // la pagina si auto-guarda su mount e submit.
                    Route::get('/auth/session-step-up', SessionStepUp::class)
                        ->name('auth.session-step-up')
                        ->middleware('throttle:10,1'),
                    Route::get('/auth/email-change/{token}', EmailChangeConfirmation::class)
                        ->name('auth.email-change.verify')
                        ->middleware('throttle:10,1'),
                    Route::get('/auth/email-change-cancel/{token}', EmailChangeCancellation::class)
                        ->name('auth.email-change.cancel')
                        ->middleware('throttle:10,1'),
                    Route::get('/{tenant:slug}/privacy-policy', PrivacyPolicy::class)
                        ->name('privacy-policy'),
                ];
            })
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnforceSessionLifetime::class,
            ], isPersistent: true);
    }
}
