<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class MfaEnrollmentBanner extends Widget
{
    protected int|string|array $columnSpan = 'full';

    // Non auto-scoperto come widget del panel: renderizzato solo dai
    // header widgets della Dashboard, altrimenti comparirebbe due volte
    // (grid content + header) e inquinerebbe Filament::getWidgets().
    protected static bool $isDiscovered = false;

    // Render sincrono: un banner di governance deve essere visibile
    // all'arrivo, senza il placeholder del lazy loading.
    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.mfa-enrollment-banner';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && $user->role === UserRole::Admin
            && blank($user->app_authentication_secret);
    }
}
