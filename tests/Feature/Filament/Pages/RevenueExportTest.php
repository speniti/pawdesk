<?php

declare(strict_types=1);

use App\Filament\Pages\RevenueDashboard;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Models\User;
use App\Support\RevenueCsv;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 10:00');

    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

function exportTreatment(Tenant $tenant, string $createdAt, int $finalPrice): Treatment
{
    $appointment = Appointment::factory()->forTenant($tenant)->create();

    return Treatment::factory()->forAppointment($appointment)
        ->create(['final_price' => $finalPrice, 'created_at' => Carbon::parse($createdAt)]);
}

test('the csv builder renders months, total and excel-italy formatting', function () {
    $monthly = array_fill(1, 12, 0);
    $monthly[1] = 123_456;
    $monthly[3] = 500;
    $monthly[12] = 12_500;

    $csv = RevenueCsv::build($monthly);

    // BOM UTF-8: Excel riconosce la codifica senza file di import.
    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('Mese;Fatturato (€)')
        // Separatore punto-e-virgola e virgola decimale: la coppia che Excel
        // italiano parsa come numero senza toccare le impostazioni.
        ->and($csv)->toContain('Gennaio;1234,56')
        ->and($csv)->toContain('Febbraio;0,00')
        ->and($csv)->toContain('Marzo;5,00')
        ->and($csv)->toContain('Dicembre;125,00')
        ->and($csv)->toEndWith("Totale;1364,56\r\n")
        // RFC 4180: righe con CRLF.
        ->and($csv)->toContain("\r\n");
});

test('the csv builder counts zero-filled months in the total', function () {
    expect(RevenueCsv::build(array_fill(1, 12, 0)))->toEndWith("Totale;0,00\r\n");
});

test('admin exports the csv of the selected year', function () {
    exportTreatment($this->tenant, '2025-03-10 10:00', 10_000);
    exportTreatment($this->tenant, '2026-01-10 10:00', 20_000);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(RevenueDashboard::class)
        ->assertActionVisible('exportCsv')
        ->set('filters', ['year' => '2025']);

    $response = $component->instance()->exportCsv();

    expect($response)->toBeInstanceOf(StreamedResponse::class)
        ->and($response->headers->get('Content-Disposition'))->toContain('fatturato-'.$this->tenant->slug.'-2025.csv');

    ob_start();
    ($response->getCallback())();
    $body = ob_get_clean();

    // Solo l'anno selezionato: il fatturato del 2026 non entra nel file.
    expect($body)->toContain('Marzo;100,00')
        ->and($body)->toContain('Totale;100,00')
        ->and($body)->not->toContain('Gennaio;200,00');
});

test('the export streams as a download response', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(RevenueDashboard::class)
        ->set('filters', ['year' => '2025'])
        ->callAction('exportCsv')
        ->assertHasNoActionErrors();
});
