<?php

declare(strict_types=1);

use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

use function Pest\Laravel\travelTo;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the calendar registers the new appointment button in the fullcalendar toolbar', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Pin both halves of the registration: the plugin renders a toolbar
    // button only when its action name appears in headerToolbar, and only
    // wires the click when the action feeds customButtons. Missing either
    // half means the button silently never appears (the same class of dead
    // wiring seen with v5 relation manager actions).
    expect($options['customButtons'])
        ->toHaveKey('createAppointment')
        ->and($options['customButtons']['createAppointment']['text'])->toBe('Nuovo appuntamento')
        ->and($options['headerToolbar']['right'])->toContain('createAppointment');
});

test('the new appointment button opens the create form aligned to the current slot', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // 14:47 sits past the slot midpoint (14:45), so flooring gives 14:30
    // where rounding to the nearest slot would give 15:00.
    travelTo(Carbon::parse('2026-12-11 14:47:00'));

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('createAppointment')
        ->assertActionMounted('create')
        ->assertSchemaStateSet([
            'start_time' => '2026-12-11 14:30',
            'end_time' => '2026-12-11 15:00',
        ]);
});

test('the prefilled slot respects the tenant slot duration', function (int $slotMinutes, string $frozenTime, string $expectedStart, string $expectedEnd) {
    $this->tenant->update(['settings' => ['slot_duration_minutes' => $slotMinutes]]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    travelTo(Carbon::parse('2026-12-11 '.$frozenTime));

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('createAppointment')
        ->assertActionMounted('create')
        ->assertSchemaStateSet([
            'start_time' => $expectedStart,
            'end_time' => $expectedEnd,
        ]);
})->with([
    '15-minute slots' => [15, '14:47:00', '2026-12-11 14:45', '2026-12-11 15:00'],
    '60-minute slots' => [60, '14:47:00', '2026-12-11 14:00', '2026-12-11 15:00'],
    'a time exactly on the slot boundary maps to itself' => [30, '14:30:00', '2026-12-11 14:30', '2026-12-11 15:00'],
]);

test('the prefilled slot survives a DST transition day', function () {
    // 2026-03-29 springs forward 02:00→03:00 in Europe/Rome: after the jump,
    // clock minutes and real minutes diverge by one hour. At 03:37 the slot
    // on the calendar grid is 03:30–04:00 — real-time addition from midnight
    // would prefill 04:30 instead.
    $this->tenant->update(['settings' => ['slot_duration_minutes' => 30]]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    travelTo(Carbon::parse('2026-03-29 03:37:00'));

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('createAppointment')
        ->assertActionMounted('create')
        ->assertSchemaStateSet([
            'start_time' => '2026-03-29 03:30',
            'end_time' => '2026-03-29 04:00',
        ]);
});

test('the new appointment button is not offered to operators who cannot create appointments', function () {
    // Admin without any tenant membership: the appointment policy denies
    // create for non-members (#92), so the button must not even render.
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // The toolbar token must go too: FullCalendar renders any toolbar token
    // without a matching custom button as an empty inert button shell, so a
    // leftover token would show a dead chip on the operator's toolbar.
    expect($options['customButtons'])->not->toHaveKey('createAppointment')
        ->and($options['headerToolbar']['right'])->not->toContain('createAppointment');

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('createAppointment')
        ->assertActionNotMounted();
});

test('creating an appointment from the button persists the prefilled slot times', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    travelTo(Carbon::parse('2026-12-11 14:47:00'));

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('createAppointment')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
        ])
        ->callMountedAction();

    // The prefilled end_time satisfies the required rule in the no-services
    // case: the create path itself is the existing one, untouched.
    $appointment = Appointment::latest()->first();

    expect($appointment)
        ->not->toBeNull()
        ->start_time->format('Y-m-d H:i')->toBe('2026-12-11 14:30')
        ->end_time->format('Y-m-d H:i')->toBe('2026-12-11 15:00')
        ->tenant_id->toBe($this->tenant->id);
});
