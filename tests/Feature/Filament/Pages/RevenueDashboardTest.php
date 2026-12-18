<?php

declare(strict_types=1);

use App\Filament\Pages\RevenueDashboard;
use App\Filament\Pages\RevenueDashboard\Widgets\RevenueChart;
use App\Filament\Resources\Users\UserResource;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Livewire\Livewire;

beforeEach(function () {
    // Pin the clock mid-year, come negli altri file revenue: le asserzioni
    // nuove sono statiche (lista anni, importi) mentre i dati crescono col
    // tempo — senza pin la CI romperebbe in modo deterministico al cambio
    // d'anno reale.
    Carbon::setTestNow('2026-06-15 10:00');

    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('authorization', function () {
    test('admin can access the revenue dashboard', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)->assertOk();
    });

    test('staff cannot access the revenue dashboard', function () {
        $staff = User::factory()->forTenant($this->tenant)->create();

        bootFilamentPanelAs($staff, $this->tenant);

        Livewire::test(RevenueDashboard::class)->assertStatus(403);
    });

    test('admin from another tenant cannot access the revenue dashboard', function () {
        $otherTenant = Tenant::factory()->create();
        $otherAdmin = User::factory()->admin()->forTenant($otherTenant)->create();

        bootFilamentPanelAs($otherAdmin, $this->tenant);

        Livewire::test(RevenueDashboard::class)->assertStatus(404);
    });
});

describe('content', function () {
    test('shows the unconfigured notice when fiscal settings are missing', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)
            ->assertOk()
            ->assertSeeText('Stima tasse non disponibile');
    });

    test('shows the estimate breakdown when fiscal settings are configured', function () {
        $this->tenant->forceFill(['settings' => [
            'tax_coefficient' => 78,
            'tax_rate' => 15,
            'inps_mode' => 'percentage',
            'inps_percentage' => 26,
        ]])->save();

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)
            ->assertOk()
            ->assertSeeText('Imponibile')
            ->assertSeeText('Imposta sostitutiva')
            ->assertSeeText('Accantonamento consigliato');
    });

    test('shows the fixed inps regime label when configured with fixed contributions', function () {
        $this->tenant->forceFill(['settings' => [
            'tax_coefficient' => 78,
            'tax_rate' => 15,
            'inps_mode' => 'fixed',
            'inps_fixed_amount' => 4500,
        ]])->save();

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)
            ->assertOk()
            ->assertSeeText('Contributi fissi (artigiani/commercianti)');
    });
});

describe('year selection', function () {
    function dashboardTreatment(Tenant $tenant, string $createdAt, int $finalPrice): Treatment
    {
        $appointment = Appointment::factory()->forTenant($tenant)->create();

        return Treatment::factory()->forAppointment($appointment)
            ->create(['final_price' => $finalPrice, 'created_at' => Carbon::parse($createdAt)]);
    }

    test('the estimate section follows the selected year', function () {
        $this->tenant->forceFill(['settings' => [
            'tax_coefficient' => 78,
            'tax_rate' => 15,
            'inps_mode' => 'percentage',
            'inps_percentage' => 26,
        ]])->save();

        dashboardTreatment($this->tenant, '2025-03-10 10:00', 10_000);
        dashboardTreatment($this->tenant, '2026-01-10 10:00', 20_000);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)
            ->assertOk()
            // Default: anno corrente.
            ->assertSeeText('Fatturato '.now()->year)
            ->assertSeeText(Number::currency(200.0, in: 'EUR', locale: 'it'))
            // Selezione dal selettore anno (stringa come dal query string).
            ->set('filters', ['year' => '2025'])
            ->assertSeeText('Fatturato 2025')
            ->assertSeeText(Number::currency(100.0, in: 'EUR', locale: 'it'));
    });

    test('the year select offers the tenant history from the first treatment to today', function () {
        dashboardTreatment($this->tenant, '2024-03-10 10:00', 10_000);

        $otherTenant = Tenant::factory()->create();
        dashboardTreatment($otherTenant, '2019-03-10 10:00', 99_999);

        bootFilamentPanelAs($this->admin, $this->tenant);

        $component = Livewire::test(RevenueDashboard::class);

        $select = collect($component->instance()->getFiltersForm()->getFlatComponents(withActions: false, withHidden: true))
            ->first(fn ($schemaComponent) => $schemaComponent instanceof Select);

        // Il valore selezionato di default è l'anno corrente.
        expect($select)->toBeInstanceOf(Select::class)
            ->and(array_keys($select->getOptions()))->toBe([2026, 2025, 2024])
            // L'età dello storico NON viene dai trattamenti degli altri saloni.
            ->and($select->getOptions())->not->toHaveKey(2019);
    });

    test('a tenant with no history gets only the current year', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $component = Livewire::test(RevenueDashboard::class);

        $select = collect($component->instance()->getFiltersForm()->getFlatComponents(withActions: false, withHidden: true))
            ->first(fn ($schemaComponent) => $schemaComponent instanceof Select);

        expect(array_keys($select->getOptions()))->toBe([2026]);
    });

    test('a future created_at cannot open future years in the select', function () {
        // Import o drift timezone possono produrre created_at oltre oggi:
        // il clamp deve tenere la dropdown decrescente e senza anni che
        // resolveYear respingerebbe comunque.
        dashboardTreatment($this->tenant, '2027-01-10 10:00', 10_000);

        bootFilamentPanelAs($this->admin, $this->tenant);

        $component = Livewire::test(RevenueDashboard::class);

        $select = collect($component->instance()->getFiltersForm()->getFlatComponents(withActions: false, withHidden: true))
            ->first(fn ($schemaComponent) => $schemaComponent instanceof Select);

        expect(array_keys($select->getOptions()))->toBe([2026]);
    });

    test('the estimate section discloses the current fiscal parameters for past years', function () {
        $this->tenant->forceFill(['settings' => [
            'tax_coefficient' => 78,
            'tax_rate' => 15,
            'inps_mode' => 'percentage',
            'inps_percentage' => 26,
        ]])->save();

        dashboardTreatment($this->tenant, '2025-03-10 10:00', 10_000);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(RevenueDashboard::class)
            ->assertOk()
            ->assertSeeText('Fatturato '.now()->year)
            // Sull'anno corrente nessun caveat: i parametri SONO attuali.
            ->assertDontSeeText('La stima usa i parametri fiscali attuali')
            ->set('filters', ['year' => '2025'])
            ->assertSeeText('La stima usa i parametri fiscali attuali');
    });
});

test('the revenue chart widget spans the full page width', function () {
    // Filament lays out header widgets on a 2-column grid by default: the
    // stats widget spans it fully, but the chart would inherit the base
    // Widget columnSpan of 1 and sit in a half-width cell (#98).
    expect((new RevenueChart)->getColumnSpan())->toBe('full');
});

test('the revenue page registers inside the Gestione navigation group', function () {
    // Admin bookkeeping surfaces live in the Gestione group like the Users
    // resource; ungrouped, the page floated at the sidebar root and its
    // sort 10 collided with Customers (#99). It comes after Utenti (10),
    // and the label is pinned against UserResource to prevent drift.
    expect(RevenueDashboard::getNavigationGroup())
        ->toBe('Gestione')
        ->toBe(UserResource::getNavigationGroup())
        ->and(RevenueDashboard::getNavigationSort())->toBe(20);
});
