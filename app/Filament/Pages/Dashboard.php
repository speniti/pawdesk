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

    /** @return array<class-string> */
    protected function getHeaderWidgets(): array
    {
        return [
            MfaEnrollmentBanner::class,
        ];
    }
}
