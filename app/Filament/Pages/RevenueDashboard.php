<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Filament\Pages\RevenueDashboard\Widgets\RevenueChart;
use App\Filament\Pages\RevenueDashboard\Widgets\RevenueStats;
use App\Filament\Pages\Tenancy\EditTenantSettings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forfettario\ForfettarioTaxEstimator;
use App\Services\TenantRevenue;
use App\Support\Money;
use App\Support\RevenueCsv;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Dashboard\Concerns\HasFilters;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class RevenueDashboard extends Page
{
    // Il selettore anno (#259) usa il meccanismo filtri del dashboard vendor:
    // $filters è #[Url] (l'anno scelto è condivisibile via query string),
    // la persistenza in sessione ha chiave tenant-scoped (getFiltersSessionKey)
    // e i widget ricevono $pageFilters iniettata e #[Reactive] — nessun
    // listener manuale. mountHasFilters() è un mount hook del trait scoperto
    // automaticamente da Livewire.
    use HasFilters;
    use HasFiltersForm;

    // Admin bookkeeping surfaces live in the Gestione group (#99), after
    // Utenti (sort 10).
    protected static string|UnitEnum|null $navigationGroup = 'Gestione';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Fatturato e tasse';

    protected static ?int $navigationSort = 20;

    protected static ?string $title = 'Fatturato e tasse';

    /**
     * Role gate for both the navigation item and the page itself: staff gets
     * a 403 (Filament's abort for inaccessible pages), cross-tenant users a
     * 404 from mount(), mirroring the tenant settings page.
     */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role === UserRole::Admin;
    }

    public function content(Schema $schema): Schema
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return $schema;
        }

        $config = $tenant->forfettarioTaxConfiguration();

        if ($config === null) {
            return $schema->components([
                $this->getFiltersFormContentComponent(),
                Section::make('Stima tasse non disponibile')
                    ->description('Compila la sezione Fiscalità (regime forfettario) nelle impostazioni dell\'attività per vedere la stima di imposte e contributi.')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->schema([
                        TextEntry::make('fiscal_settings')
                            ->label('')
                            ->state('Apri le impostazioni')
                            ->url(fn (): string => EditTenantSettings::getUrl())
                            ->color('primary'),
                    ])
                    ->columns(1),
            ]);
        }

        $revenue = app(TenantRevenue::class);
        // L'anno arriva dai filtri pagina (manipolabili da client Livewire):
        // resolveYear valida contro lo storico del salone prima di toccare
        // una query, con fallback sull'anno corrente.
        $year = $revenue->resolveYear($tenant, $this->filters['year'] ?? null);
        $revenueCents = $revenue->totalForYear($tenant, $year);
        $estimate = app(ForfettarioTaxEstimator::class)->estimate($revenueCents, $config);

        // Su un anno chiuso la stima usa la configurazione fiscale di oggi
        // (coefficiente, INPS, aliquota): il caveat rende onesta la lettura
        // storica quando i parametri sono cambiati nel frattempo.
        $estimateCaveat = $year === now()->year
            ? ''
            : ' La stima usa i parametri fiscali attuali.';

        return $schema->components([
            $this->getFiltersFormContentComponent(),
            Section::make('Come si calcola la stima')
                ->description('Regime forfettario: l\'imposta sostitutiva si applica all\'imponibile ridotto dai contributi previdenziali, che restano comunque dovuti.'.$estimateCaveat)
                ->icon(Heroicon::OutlinedCalculator)
                ->schema([
                    TextEntry::make('revenue')
                        ->label('Fatturato '.$year)
                        ->state(Money::formatCents($revenueCents)),
                    TextEntry::make('taxable_income')
                        ->label("Imponibile (coefficiente {$config->coefficientPercent}%)")
                        ->state(Money::formatCents($estimate->taxableIncomeCents))
                        ->helperText('Fatturato × coefficiente di redditività'),
                    TextEntry::make('inps')
                        ->label('Contributi INPS stimati')
                        ->state(Money::formatCents($estimate->inpsContributionsCents))
                        ->helperText($config->inpsMode->getLabel()),
                    TextEntry::make('substitute_tax')
                        ->label("Imposta sostitutiva ({$config->substituteTaxRatePercent}%)")
                        ->state(Money::formatCents($estimate->substituteTaxCents))
                        ->helperText('Applicata all\'imponibile al netto dei contributi'),
                    TextEntry::make('total_tax')
                        ->label('Totale tasse stimate')
                        ->state(Money::formatCents($estimate->totalTaxCents))
                        ->color('danger'),
                    TextEntry::make('set_aside')
                        ->label('Accantonamento consigliato')
                        ->state(Number::percentage($estimate->setAsideRate() * 100, maxPrecision: 1, locale: 'it'))
                        ->helperText('Quota del fatturato da mettere da parte, contributi inclusi')
                        ->color('success'),
                ])
                ->columns(3),
        ]);
    }

    /** Pubblico perché l'azione header lo invoca: restituire il download direttamente rende il flusso testabile. */
    public function exportCsv(): StreamedResponse
    {
        // Guard esplicito invece di assert() (no-op con zend.assertions
        // spente in produzione): stessa disciplina del gate di mount().
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        abort_unless($tenant instanceof Tenant, 404);

        $revenue = app(TenantRevenue::class);
        $year = $revenue->resolveYear($tenant, $this->filters['year'] ?? null);
        $monthly = $revenue->monthlyForYear($tenant, $year);

        return response()->streamDownload(
            function () use ($monthly): void {
                echo RevenueCsv::build($monthly);
            },
            "fatturato-{$tenant->slug}-{$year}.csv",
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /** La barra filtri del selettore anno (#259), schema "filtersForm" con statePath "filters" dal trait. */
    public function filtersForm(Schema $schema): Schema
    {
        $tenant = Filament::getTenant();

        $currentYear = now()->year;
        $firstYear = $tenant instanceof Tenant
            ? app(TenantRevenue::class)->firstTreatmentYear($tenant) ?? $currentYear
            : $currentYear;

        // Un created_at nel futuro (import, drift timezone) non deve
        // costruire opzioni ascendenti né offrire anni che resolveYear
        // respingerebbe comunque: clamp al corrente.
        $firstYear = min($firstYear, $currentYear);

        // Dal più recente al più vecchio: l'ultima annualità è il caso d'uso
        // più frequente e si trova in cima alla dropdown.
        $years = range($currentYear, $firstYear);

        return $schema
            ->components([
                Select::make('year')
                    ->label('Anno')
                    // phpstan: il contratto vendor vuole array<string>, i
                    // valori arrivano comunque stringhe via query string e
                    // resolveYear li normalizza.
                    ->options(array_combine($years, array_map(strval(...), $years)))
                    ->default((string) $currentYear)
                    ->live(),
            ]);
    }

    /** Stesso rendering della Dashboard vendor: il form filtri sopra i widget. */
    public function getFiltersFormContentComponent(): Component
    {
        return EmbeddedSchema::make('filtersForm');
    }

    /** Same tenant-membership gate as the tenant settings page: cross-tenant users get a 404. */
    public function mount(): void
    {
        $user = Filament::auth()->user();
        $tenant = Filament::getTenant();

        abort_unless(
            $user instanceof User && $tenant instanceof Tenant && $user->canAccessTenant($tenant),
            404,
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportCsv')
                ->label('Esporta CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    /** @return array<class-string<RevenueChart|RevenueStats>> */
    protected function getHeaderWidgets(): array
    {
        return [RevenueStats::class, RevenueChart::class];
    }
}
