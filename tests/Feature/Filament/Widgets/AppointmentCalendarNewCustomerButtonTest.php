<?php

declare(strict_types=1);

use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the calendar registers the new customer button in the fullcalendar toolbar', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Pin both halves of the registration: the plugin renders a toolbar
    // button only when its action name appears in headerToolbar, and only
    // wires the click when the action feeds customButtons (the click mounts
    // the action by name, vendor calendar.ts). Missing either half means
    // the button silently never appears.
    expect($options['customButtons'])
        ->toHaveKey('newCustomer')
        ->and($options['customButtons']['newCustomer']['text'])->toBe('Nuovo cliente')
        ->and($options['headerToolbar']['right'])->toContain('newCustomer')
        ->and($options['headerToolbar']['right'])->not->toContain('createAppointment');
});

test('the new customer button mounts the first visit wizard', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('newCustomer')
        ->assertActionMounted('newCustomer')
        ->assertSchemaStateSet(['phone_country' => 'IT']);
});

test('the new customer button is not offered to operators who cannot create customers', function () {
    // Admin without any tenant membership: the customer policy denies
    // create for non-members (#92), so the button must not even render.
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // The toolbar token must go too: FullCalendar renders any toolbar token
    // without a matching custom button as an empty inert button shell, so a
    // leftover token would show a dead chip on the operator's toolbar.
    // Since #265 removed the ungated "refresh" button, an operator with no
    // capability at all leaves the calendar with NO custom buttons: the
    // vendor omits the whole customButtons key in that case.
    expect($options['customButtons'] ?? [])->not->toHaveKey('newCustomer')
        ->and($options['headerToolbar']['right'])->not->toContain('newCustomer');

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('newCustomer')
        ->assertActionNotMounted();
});

test('recording a first visit from the calendar toolbar persists the customer in the current tenant', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Silvia',
            'last_name' => 'Moretti',
            'phone' => '+39 333 777 8888',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        // The calendar-surface branch of the action's after() hook:
        // refreshEvents dispatches the browser event the plugin's JS
        // listens to, so a booked appointment lands on the grid without a
        // manual refresh (vendor Calendar::refreshEvents).
        ->assertDispatched('filament-calendar--refresh');

    $customer = Customer::query()->where('last_name', 'Moretti')->first();

    expect($customer)
        ->not->toBeNull()
        ->tenant_id->toBe($this->tenant->id)
        ->and(Pet::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});
