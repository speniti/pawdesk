<?php

declare(strict_types=1);

namespace App\Filament\Pages\RevenueDashboard\Widgets;

use App\Filament\Pages\RevenueDashboard;
use App\Models\Tenant;
use App\Services\Forfettario\ForfettarioTaxEstimator;
use App\Services\TenantRevenue;
use App\Support\Money;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class RevenueStats extends BaseWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = null;

    /**
     * Defense in depth: the widget renders only inside the admin-gated page,
     * but keep the page's role gate here so it can never be exposed by
     * registering it elsewhere (e.g. on a staff-visible page).
     */
    public static function canView(): bool
    {
        return RevenueDashboard::canAccess();
    }

    /** Threshold usage color: danger once 80% of the forfettario limit is reached. */
    public static function thresholdColor(int $ytdCents): string
    {
        return $ytdCents / ForfettarioTaxEstimator::REVENUE_LIMIT_CENTS >= 0.8 ? 'danger' : 'gray';
    }

    /** @return array<int, Stat> */
    protected function getStats(): array
    {
        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();
        $revenue = app(TenantRevenue::class);
        // Anno del selettore pagina (#259): validated fallback su quello
        // corrente, il valore arriva da una proprietà Livewire manipolabile.
        $year = $revenue->resolveYear($tenant, $this->pageFilters['year'] ?? null);
        $isCurrentYear = $year === now()->year;

        $ytd = $revenue->totalForYear($tenant, $year);

        // Anno in corso: confronto "stesso periodo" fino a oggi; anni chiusi:
        // anno intero contro anno intero — la parte già trascorsa di un anno
        // passato non è mancato, è finito.
        $referenceCents = $isCurrentYear
            ? $revenue->totalBetween(
                $tenant,
                now()->subYear()->startOfYear(),
                now()->subYear()->endOfDay(),
            )
            : $revenue->totalForYear($tenant, $year - 1);

        $config = $tenant->forfettarioTaxConfiguration();
        $estimate = $config !== null
            ? app(ForfettarioTaxEstimator::class)->estimate($ytd, $config)
            : null;

        return [
            Stat::make("Fatturato {$year}", Money::formatCents($ytd))
                ->description($this->yoyDescription($ytd, $referenceCents, $year - 1, $isCurrentYear))
                ->descriptionIcon($this->yoyIcon($ytd, $referenceCents))
                ->descriptionColor($this->yoyColor($ytd, $referenceCents)),

            $estimate !== null
                ? Stat::make("Stima tasse {$year}", Money::formatCents($estimate->totalTaxCents))
                    ->description('INPS '.Money::formatCents($estimate->inpsContributionsCents)
                        .' + imposta '.Money::formatCents($estimate->substituteTaxCents))
                    ->descriptionColor('warning')
                : Stat::make("Stima tasse {$year}", '—')
                    ->description('Configura la sezione Fiscalità nelle impostazioni')
                    ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                    ->descriptionColor('warning'),

            $estimate !== null
                ? Stat::make('Da accantonare', Number::percentage($estimate->setAsideRate() * 100, maxPrecision: 1, locale: 'it'))
                    ->description('≈ '.Money::formatCents((int) round($estimate->setAsideRate() * 10_000)).' ogni 100 € incassati')
                    ->descriptionColor('success')
                : Stat::make('Da accantonare', '—')
                    ->description('Richiede la configurazione fiscale')
                    ->descriptionColor('gray'),

            Stat::make('Soglia forfettario', Number::percentage(
                $ytd / ForfettarioTaxEstimator::REVENUE_LIMIT_CENTS * 100,
                maxPrecision: 1,
                locale: 'it',
            ))
                ->description(Money::formatCents($ytd).' su '.Money::formatCents(ForfettarioTaxEstimator::REVENUE_LIMIT_CENTS))
                ->descriptionIcon(Heroicon::OutlinedFlag)
                ->descriptionColor(self::thresholdColor($ytd)),
        ];
    }

    /** @return 'success' | 'danger' | 'gray' */
    private function yoyColor(int $ytd, int $referenceCents): string
    {
        if ($referenceCents === 0) {
            return 'gray';
        }

        return $ytd >= $referenceCents ? 'success' : 'danger';
    }

    private function yoyDescription(int $ytd, int $referenceCents, int $comparisonYear, bool $samePeriod): string
    {
        if ($referenceCents === 0) {
            return $samePeriod
                ? 'Nessun dato nello stesso periodo dell\'anno scorso'
                : "Nessun dato nel {$comparisonYear}";
        }

        $delta = ($ytd - $referenceCents) / $referenceCents * 100;

        return ($delta >= 0 ? '+' : '').Number::percentage($delta, maxPrecision: 1, locale: 'it')
            .($samePeriod ? ' vs stesso periodo '.$comparisonYear : ' vs '.$comparisonYear);
    }

    private function yoyIcon(int $ytd, int $referenceCents): Heroicon
    {
        if ($referenceCents === 0) {
            return Heroicon::OutlinedMinus;
        }

        return $ytd >= $referenceCents ? Heroicon::OutlinedArrowTrendingUp : Heroicon::OutlinedArrowTrendingDown;
    }
}
