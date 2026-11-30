<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\MfaEnrollmentBanner;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $navigationLabel = 'Calendario';

    protected static ?string $title = 'Calendario';

    // L'area header widgets usa 2 colonne di default (vendor): con 1 il banner
    // governa l'intera larghezza a OGNI breakpoint — il macro gridColumn del
    // vendor mappa 'full' solo su lg (>=1024px), sotto resterebbe mezza larghezza.
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /** @return array<class-string> */
    protected function getHeaderWidgets(): array
    {
        return [
            MfaEnrollmentBanner::class,
        ];
    }
}
