<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Size;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Models\User;
use App\Notifications\AppointmentConfirmedNotification;
use App\Services\AppointmentPriceCalculator;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('calendar widget is registered in filament panel', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widgets = filament()->getWidgets();
    expect($widgets)->toContain(AppointmentCalendar::class);
});

test('calendar widget renders on dashboard', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->assertOk();
});

test('appointments appear as events in calendar', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'name' => 'Fido',
    ]);

    $startTime = now()->addDay()->setTime(10, 0);
    $endTime = $startTime->copy()->addHours(2);

    Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => $startTime,
        'end_time' => $endTime,
        'status' => AppointmentStatus::Confirmed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $start = $startTime->copy()->startOfWeek()->toIso8601String();
    $end = $startTime->copy()->endOfWeek()->toIso8601String();

    $component = Livewire::test(AppointmentCalendar::class);

    $events = $component->instance()->fetchEvents($start, $end);

    expect($events)->toHaveCount(1);

    $event = $events[0];
    expect($event->title)->toBe('Fido - '.$customer->fullName)
        ->and($event->start->toDateString())->toBe($startTime->toDateString());
});

test('fetchEvents degrades to no events on a forged range', function (string $start, string $end, bool $seed) {
    // #325: i parametri arrivano dal JS di FullCalendar — una request
    // craftata può mandare qualsiasi stringa. Carbon::parse diretto lancerebbe
    // InvalidFormatException → 500: il range non interpretabile degrada a
    // lista vuota esplicita, mai un bound fantasma ("oggi").
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Il contratto both-or-nothing è pinato SOLO con un appuntamento nel
    // window del bound legittimo: su DB vuoto anche una regressione
    // half-range (usa il solo bound parseabile) resterebbe verde.
    if ($seed) {
        Appointment::factory()->forTenant($this->tenant)->create(['start_time' => '2026-06-15 09:00:00']);
    }

    $events = Livewire::test(AppointmentCalendar::class)
        ->instance()
        ->fetchEvents($start, $end);

    expect($events)->toBe([]);
})->with([
    'start malformato, end legittimo' => ['99-99-9999', '2026-06-30T00:00:00+00:00', true],
    'end malformato, start legittimo' => ['2026-06-01T00:00:00+00:00', 'not-a-date', true],
    'entrambi malformati' => ['99-99-9999', '9999-99-99', false],
]);

test('a forged drag-and-drop range is ignored instead of a 500', function (string $start, ?string $end) {
    // #328: edit() del plugin parsa le stringhe client con Carbon::parse
    // nudo — garbage → InvalidFormatException → 500. Override fail-closed:
    // range non interpretabile → nessun cambiamento, nessuna notifica (pin
    // re-review), il calendario si risincronizza per revertire la optimistic
    // UI. Il pin è su ENTRAMBI i canali: il fake Laravel copre le
    // notifiche customer-facing, assertNotNotified la toast Filament di
    // success() (che gira su NotificationMailbox, invisibile al fake).
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => '2026-06-10 09:00:00',
        'end_time' => '2026-06-10 10:00:00',
        'status' => AppointmentStatus::Confirmed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('edit', $appointment->id, $start, $end, false);

    Notification::assertNothingSent();
    FilamentNotification::assertNotNotified();

    expect($appointment->refresh())
        ->start_time->format('Y-m-d H:i')->toBe('2026-06-10 09:00')
        ->and($appointment->end_time->format('Y-m-d H:i'))->toBe('2026-06-10 10:00');
})->with([
    'start malformato, end legittimo' => ['99-99-9999', '2026-06-11T10:00:00+00:00'],
    'end malformato, start legittimo' => ['2026-06-11T09:00:00+00:00', 'not-a-date'],
]);

test('a crafted drag cannot move a terminal appointment', function (AppointmentStatus $status) {
    // #329: i flag editable/startEditable degli Event sono solo client —
    // il guard server-side applica lo stesso contratto alla request
    // craftata: la timeline di un Completed/Cancelled/NoShow è storico e
    // non si sposta. Il path modale resta deliberatamente fuori: un
    // Completed è modificabile via modal per note/prezzi (policy
    // permissiva + transition rule sullo status), pinnato dal test del
    // form — la transition rule copre lo STATUS, non la timeline.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => '2026-06-10 09:00:00',
        'end_time' => '2026-06-10 10:00:00',
        'status' => $status,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('edit', $appointment->id, '2026-06-11T09:00:00+02:00', '2026-06-11T10:00:00+02:00', false);

    expect($appointment->refresh())
        ->start_time->format('Y-m-d H:i')->toBe('2026-06-10 09:00')
        ->and($appointment->end_time->format('Y-m-d H:i'))->toBe('2026-06-10 10:00');
})->with([
    'completed' => AppointmentStatus::Completed,
    'cancelled' => AppointmentStatus::Cancelled,
    'no show' => AppointmentStatus::NoShow,
]);

test('the all-day slot is disabled by ruling', function () {
    // Ruling #328-2: gli appuntamenti non hanno un concetto all-day — il
    // ramo end-null dell'edit() resta raggiungibile solo da request
    // craftata.
    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);

    expect($component->instance()->getAllDaySlot())->toBeFalse();
});

test('an all-day drag without end preserves the existing end time', function () {
    // Ruling #328: end null NON scrive null sulla colonna NOT NULL —
    // conserva l'end esistente: il drag sposta solo l'inizio. Ramo
    // craft-only da ruling #328-2 (slot all-day disabilitato): il pin resta
    // il contratto fail-closed per le request craftate.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => '2026-06-10 09:00:00',
        'end_time' => '2026-06-10 10:00:00',
        'status' => AppointmentStatus::Confirmed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        // Offset +02:00 come il client FullCalendar reale in Europe/Rome.
        ->call('edit', $appointment->id, '2026-06-11T09:00:00+02:00', null, true);

    expect($appointment->refresh())
        ->start_time->format('Y-m-d H:i')->toBe('2026-06-11 09:00')
        ->and($appointment->end_time->format('Y-m-d H:i'))->toBe('2026-06-10 10:00');
});

test('completed and cancelled appointments are not editable', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    $startTime = now()->startOfWeek()->addDay()->setTime(10, 0);

    $completedAppointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
        'status' => AppointmentStatus::Completed,
    ]);

    $requestedAppointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => $startTime->copy()->addDays(2),
        'end_time' => $startTime->copy()->addDays(2)->addHours(2),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $start = $startTime->copy()->startOfWeek()->toIso8601String();
    $end = $startTime->copy()->endOfWeek()->toIso8601String();

    $component = Livewire::test(AppointmentCalendar::class);
    $events = $component->instance()->fetchEvents($start, $end);

    $completedEvent = collect($events)->first(fn ($e) => $e->id === (string) $completedAppointment->id);
    $requestedEvent = collect($events)->first(fn ($e) => $e->id === (string) $requestedAppointment->id);

    expect($completedEvent->editable)->toBeFalse()
        ->and($completedEvent->startEditable)->toBeFalse()
        ->and($requestedEvent->editable)->toBeTrue()
        ->and($requestedEvent->startEditable)->toBeTrue();
});

test('calendar widget scopes appointments to tenant', function () {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherPet = Pet::factory()->create([
        'customer_id' => $otherCustomer->id,
        'tenant_id' => $otherTenant->id,
    ]);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    $startTime = now()->addDay()->setTime(10, 0);

    Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
    ]);

    Appointment::factory()->create([
        'customer_id' => $otherCustomer->id,
        'pet_id' => $otherPet->id,
        'tenant_id' => $otherTenant->id,
        'start_time' => $startTime,
        'end_time' => $startTime->copy()->addHours(2),
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $start = $startTime->copy()->startOfWeek()->toIso8601String();
    $end = $startTime->copy()->endOfWeek()->toIso8601String();

    $component = Livewire::test(AppointmentCalendar::class);
    $events = $component->instance()->fetchEvents($start, $end);

    expect($events)->toHaveCount(1);
});

test('drag and drop updates appointment times', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    $originalStart = now()->addDay()->setTime(10, 0);
    $originalEnd = $originalStart->copy()->addHours(2);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => $originalStart,
        'end_time' => $originalEnd,
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $newStart = $originalStart->copy()->addHour();
    $newEnd = $originalEnd->copy()->addHour();

    Livewire::test(AppointmentCalendar::class)
        ->call('edit', $appointment->id, $newStart->toIso8601String(), $newEnd->toIso8601String(), false)
        ->assertNotified();

    expect($appointment->refresh())
        ->start_time->toDateString()->toBe($newStart->toDateString())
        ->start_time->format('H:i')->toBe($newStart->format('H:i'));
});

test('pet options are filtered by selected customer', function () {
    $customer1 = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $customer2 = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet1 = Pet::factory()->create(['customer_id' => $customer1->id, 'tenant_id' => $this->tenant->id, 'name' => 'Fido']);
    $pet2 = Pet::factory()->create(['customer_id' => $customer2->id, 'tenant_id' => $this->tenant->id, 'name' => 'Rex']);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer1->id,
        ]);

    // Assert pet1 is available and pet2 is not by checking the form field
    $component->assertFormFieldExists('pet_id', function (Select $field) use ($pet1, $pet2) {
        $options = $field->getOptions();
        expect($options)->toHaveKey((string) $pet1->id)
            ->and($options)->not->toHaveKey((string) $pet2->id);

        return true;
    });
});

test('status field is editable in edit form', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHours(2),
        'status' => AppointmentStatus::Confirmed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->assertFormFieldExists('status', fn (Select $field) => ! $field->isDisabled());
});

test('view action shows status transition buttons for valid transitions', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHours(2),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->assertActionExists('confirmed')
        ->assertActionExists('cancelled');
});

test('status transition action updates appointment status', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHours(2),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->callAction('confirmed');

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Confirmed);
});

test('completed appointment has no status transition actions', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHours(2),
        'status' => AppointmentStatus::Completed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->assertActionDoesNotExist('confirmed')
        ->assertActionDoesNotExist('cancelled');
});

test('appointment policy allows CRUD for staff', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHours(2),
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect($this->admin->can('view', $appointment))->toBeTrue()
        ->and($this->admin->can('update', $appointment))->toBeTrue()
        ->and($this->admin->can('delete', $appointment))->toBeTrue()
        ->and($this->admin->can('create', Appointment::class))->toBeTrue();
});

test('creating appointment syncs services with pivot data', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id, 'size' => Size::Small]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 5000,
        'duration_minutes' => 60,
        'variations' => [
            ['size' => 'small', 'coat' => 'short', 'price' => 3500, 'duration_minutes' => 75],
        ],
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    $component = Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction();

    $appointment = Appointment::latest()->first();
    $pivot = $appointment->services()->first()->pivot;

    expect($pivot->applied_price)->toBe(3500)
        ->and($pivot->duration_minutes)->toBe(75);
});

test('pivot uses base price and duration when no combination matches', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id, 'size' => Size::Large]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 5000,
        'duration_minutes' => 45,
        'variations' => [
            ['size' => 'large', 'coat' => 'long', 'price' => 3500, 'duration_minutes' => 90],
        ],
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction();

    $appointment = Appointment::latest()->first();
    $pivot = $appointment->services()->first()->pivot;

    expect($pivot->applied_price)->toBe(5000)
        ->and($pivot->duration_minutes)->toBe(45);
});

test('end_time is auto-calculated from services duration on create', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service1 = Service::factory()->create(['tenant_id' => $this->tenant->id, 'duration_minutes' => 30]);
    $service2 = Service::factory()->create(['tenant_id' => $this->tenant->id, 'duration_minutes' => 45]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service1->id, (string) $service2->id],
        ])
        ->callMountedAction();

    $appointment = Appointment::latest()->first();
    expect($appointment->end_time->format('H:i'))->toBe('11:15');
});

test('edit completing the appointment generates treatment totals from the new services', function () {
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::InProgress,
    ]);
    $oldService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 2000,
        'duration_minutes' => 30,
    ]);
    $newService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 5000,
        'duration_minutes' => 60,
    ]);
    $appointment->services()->sync(
        AppointmentPriceCalculator::buildPivotData(
            Service::where('id', $oldService->id)->get(),
            $pet,
        ),
    );

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm([
            'services' => [(string) $newService->id],
            'status' => AppointmentStatus::Completed->value,
        ])
        ->callMountedAction();

    $treatment = $appointment->treatment()->first();

    expect($treatment)->not->toBeNull()
        ->actual_duration_minutes->toBe(60)
        ->final_price->toBe(5000);
});

test('illegal status transition via edit form is rejected', function () {
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Cancelled,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['status' => AppointmentStatus::Completed->value])
        ->callMountedAction()
        ->assertHasFormErrors(['status' => 'Lo stato Completato non è raggiungibile da Annullato.']);

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and(Treatment::count())->toBe(0);

    Notification::assertNothingSent();
});

test('legal status transition via edit form is allowed', function () {
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['status' => AppointmentStatus::Confirmed->value])
        ->callMountedAction();

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Confirmed);

    Notification::assertSentTo($customer, AppointmentConfirmedNotification::class);
});

test('saving the edit form without changing the status still works', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['internal_notes' => 'note aggiornate'])
        ->callMountedAction();

    expect($appointment->refresh())
        ->internal_notes->toBe('note aggiornate')
        ->status->toBe(AppointmentStatus::Requested)
        ->and(Treatment::count())->toBe(0);
});

test('a forged non-initial status is inert when creating an appointment', function (AppointmentStatus $status) {
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->addHour()->format('Y-m-d H:i'),
            'status' => $status->value,
        ])
        ->callMountedAction();

    // The status field is not part of the create form, so a forged status
    // never reaches the save path: the appointment lands on the model
    // default and the state machine stays inviolable.
    $appointment = Appointment::latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->status->toBe(AppointmentStatus::Requested)
        ->and(Treatment::count())->toBe(0);

    Notification::assertNothingSent();
})->with([
    'confirmed' => AppointmentStatus::Confirmed,
    'in progress' => AppointmentStatus::InProgress,
    'completed' => AppointmentStatus::Completed,
    'cancelled' => AppointmentStatus::Cancelled,
    'no show' => AppointmentStatus::NoShow,
]);

test('create form hides the status field', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('create')
        ->assertFormFieldExists('status', fn (Select $field) => $field->isHidden());
});

test('edit form only offers the current and reachable statuses', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Confirmed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->assertFormFieldExists('status', function (Select $field) {
            expect($field->getOptions())->toBe([
                AppointmentStatus::Cancelled->value => AppointmentStatus::Cancelled->getLabel(),
                AppointmentStatus::Confirmed->value => AppointmentStatus::Confirmed->getLabel(),
                AppointmentStatus::InProgress->value => AppointmentStatus::InProgress->getLabel(),
                AppointmentStatus::NoShow->value => AppointmentStatus::NoShow->getLabel(),
            ]);

            return true;
        });
});

test('edit form for a terminal status only offers the current status and still saves', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Completed,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit');

    $component->assertFormFieldExists('status', function (Select $field) {
        expect($field->getOptions())->toBe([
            AppointmentStatus::Completed->value => AppointmentStatus::Completed->getLabel(),
        ]);

        return true;
    });

    $component
        ->fillForm(['internal_notes' => 'note su appuntamento completato'])
        ->callMountedAction();

    expect($appointment->refresh())
        ->internal_notes->toBe('note su appuntamento completato')
        ->status->toBe(AppointmentStatus::Completed);
});

test('edit form rejects a status that is not a valid case', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['status' => 'not_a_real_status'])
        ->callMountedAction()
        ->assertHasFormErrors(['status']);

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Requested)
        ->and(Treatment::count())->toBe(0);
});

test('the save guard halts illegal transitions without writing', function () {
    Notification::fake();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Cancelled,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    $guard = Closure::bind(
        fn (AppointmentCalendar $calendar, Appointment $record, mixed $status) => $calendar->assertLegalStatusTransition($record, $status),
        null,
        AppointmentCalendar::class,
    );

    try {
        $guard($widget, $appointment, AppointmentStatus::Completed->value);
        $this->fail('The guard should have halted the illegal transition.');
    } catch (Halt) {
        // Expected: the save path stops before any write.
    }

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and(Treatment::count())->toBe(0);

    $component->assertNotified('Transizione non consentita');
});

test('the save guard passes unchanged and legal transitions without notifying', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $requested = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);
    $cancelled = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(12, 0),
        'end_time' => now()->addDay()->setTime(13, 0),
        'status' => AppointmentStatus::Cancelled,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    $guard = Closure::bind(
        fn (AppointmentCalendar $calendar, Appointment $record, mixed $status) => $calendar->assertLegalStatusTransition($record, $status),
        null,
        AppointmentCalendar::class,
    );

    $guard($widget, $cancelled, AppointmentStatus::Cancelled->value);
    $guard($widget, $cancelled, AppointmentStatus::Cancelled);
    $guard($widget, $requested, AppointmentStatus::Confirmed->value);

    $component->assertNotNotified();
});

test('edit save rejects a transition made illegal by a concurrent update', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $originalNotes = $appointment->internal_notes;

    $component = Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm([
            'status' => AppointmentStatus::Confirmed->value,
            'internal_notes' => 'note che non devono essere salvate',
        ]);

    // Simulate a concurrent transition after the form was filled. Livewire
    // rehydrates the record from the database on the submitting request, so
    // the validation layer already sees the persisted status and rejects
    // the now-illegal transition before the save path is reached.
    Appointment::query()->whereKey($appointment->id)->update([
        'status' => AppointmentStatus::Cancelled->value,
    ]);

    $component
        ->callMountedAction()
        ->assertHasFormErrors(['status' => 'Lo stato Confermato non è raggiungibile da Annullato.']);

    expect($appointment->refresh())
        ->status->toBe(AppointmentStatus::Cancelled)
        ->internal_notes->toBe($originalNotes)
        ->and(Treatment::count())->toBe(0);
});

test('transition status action re-verifies against the persisted record', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Stale in-memory status: the row already moved on to a terminal state.
    Appointment::query()->whereKey($appointment->id)->update([
        'status' => AppointmentStatus::Cancelled->value,
    ]);

    $widget = Livewire::test(AppointmentCalendar::class);
    $component = $widget->instance();
    assert($component instanceof AppointmentCalendar);

    $transitionStatus = Closure::bind(
        fn (AppointmentCalendar $calendar, Appointment $record, AppointmentStatus $nextStatus) => $calendar->transitionStatus($record, $nextStatus),
        null,
        AppointmentCalendar::class,
    );

    $transitionStatus($component, $appointment, AppointmentStatus::Confirmed);

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Cancelled);
});

test('a failing services sync rolls back the created appointment', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 3500,
        'duration_minutes' => 60,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Sabotage the pivot insert so the sync fails after the create has run.
    $hookFired = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$hookFired): void {
        if (str_starts_with(mb_ltrim($query), 'insert') && str_contains($query, 'appointment_service')) {
            $hookFired = true;

            throw new RuntimeException('Simulated pivot sync failure.');
        }
    });

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    $save = Closure::bind(
        fn (AppointmentCalendar $calendar, array $data, string $model) => $calendar->save($data, $model),
        null,
        AppointmentCalendar::class,
    );

    $data = [
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'user_id' => $this->admin->id,
        'status' => AppointmentStatus::Requested->value,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'services' => [$service->id],
    ];

    try {
        $save($widget, $data, Appointment::class);
        $this->fail('The sync failure should propagate out of save().');
    } catch (RuntimeException $exception) {
        // PHPUnit's AssertionFailedError extends RuntimeException: without
        // this rethrow the intentional $this->fail() above would be
        // swallowed and the test would fail later with a wrong message.
        if ($exception instanceof AssertionFailedError) {
            throw $exception;
        }
    }

    // #80: create and sync are atomic — no appointment left behind without
    // its services, no half-written pivot, no orphan treatment. hookFired
    // proves the counts are zero because of the rollback, not because
    // save() never reached the sync.
    expect($hookFired)->toBeTrue()
        ->and(Appointment::count())->toBe(0)
        ->and(Treatment::count())->toBe(0)
        ->and(DB::table('appointment_service')->count())->toBe(0);
});

test('creating an appointment directly as completed syncs the treatment totals', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 3500,
        'duration_minutes' => 60,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    // Calling save() directly bypasses the form's state-machine rule: this
    // is exactly the non-form path that can land on Completed (#80).
    $save = Closure::bind(
        fn (AppointmentCalendar $calendar, array $data, string $model) => $calendar->save($data, $model),
        null,
        AppointmentCalendar::class,
    );

    $appointment = $save($widget, [
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'user_id' => $this->admin->id,
        'status' => AppointmentStatus::Completed->value,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'services' => [$service->id],
    ], Appointment::class);

    // save() is typed Model|false for the generic calendar; this path
    // returns the created appointment, or it would have failed above.
    assert($appointment instanceof Appointment);

    expect($appointment->status)->toBe(AppointmentStatus::Completed)
        ->and($appointment->services)->toHaveCount(1)
        // The observer generated the treatment before the pivot existed;
        // the totals must be refreshed from the synced pivot, not stay zero.
        ->and($appointment->treatment->final_price)->toBe(3500)
        ->and($appointment->treatment->actual_duration_minutes)->toBe(60);
});

test('save refuses to write when the operator cannot create appointments', function () {
    // #221: l'authorize del CreateAction vendor è un bool congelato alla
    // configurazione dell'azione (InteractsWithCalendarActions::
    // configureCreateAction, ->authorize($resource::canCreate())): se un
    // refactor del vendor o un override locale lo perde, il mount Livewire
    // resta invocabile dal client e save() è l'ultimo filtro prima del
    // write — il sink di OGNI percorso CreateAction del calendario (slot
    // click incluso); il wizard della toolbar usa il service direttamente
    // col suo authorize sulla customer policy (ruling #240). Guard
    // belt-and-braces sul punto unico. save() è protected (firma dettata
    // dal plugin): il test la invoca direttamente, aggirando l'authorize
    // upstream — esattamente lo scenario difeso.
    // Il fake Laravel copre l'observer: sotto la mutazione "guard rimossa"
    // il create va a segno e AppointmentObserver notificherebbe i clienti —
    // la toast Filament della guard, invece, vive sul mailbox (per-container)
    // e assertNotified funziona senza fake (coerenza con gli altri test che
    // lo attivano).
    Notification::fake();

    $outsider = User::factory()->forTenant(Tenant::factory()->create())->create();
    bootFilamentPanelAs($outsider, $this->tenant);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    expect($outsider->can('create', Appointment::class))->toBeFalse()
        ->and(Appointment::count())->toBe(0);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    $save = Closure::bind(
        fn (AppointmentCalendar $calendar, array $data, string $model) => $calendar->save($data, $model),
        null,
        AppointmentCalendar::class,
    );

    // end_time esplicito: senza services il service non lo calcola e la
    // colonna è NOT NULL — con dati incompleti la mutazione (guard rimossa)
    // morirebbe su una QueryException invece che sul write riuscito, e il
    // pin sul count sarebbe verde per il motivo sbagliato.
    $data = [
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'end_time' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
    ];

    expect(fn () => $save($widget, $data, Appointment::class))->toThrow(Halt::class);

    $component->assertNotified('Creazione non consentita');

    expect(Appointment::count())->toBe(0);
});

test('a forged groomer is rejected on the calendar edit path', function () {
    // #237: l'edit del calendario passa per lo schema AppointmentForm — la
    // regola groomerRule copre anche questo percorso (lo state riempito dal
    // record non deve aprire la porta a un user_id forgiato di altro
    // tenant).
    $otherTenant = Tenant::factory()->create();
    $foreignGroomer = User::factory()->admin()->forTenant($otherTenant)->create();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->admin->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['user_id' => (string) $foreignGroomer->id])
        ->callMountedAction()
        ->assertHasFormErrors(['user_id']);

    expect($appointment->refresh()->user_id)->toBe($this->admin->id);
});

test('the calendar edit accepts a same-tenant groomer change', function () {
    // #237: il positivo — la regola non deve bloccare i cambi legittimi
    // del toelettatore (reassegnazione tra operatori del salone).
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $groomer = User::factory()->forTenant($this->tenant)->create();
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->call('select', $appointment->id)
        ->mountAction('edit')
        ->fillForm(['user_id' => (string) $groomer->id])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($appointment->refresh()->user_id)->toBe($groomer->id);
});

test('the calendar edit write boundary degrades a forged groomer', function () {
    // #339: l'edit del calendario bypassa il booking service — il suo write
    // boundary è il closure ->using(). La groomerRule valida lo schema, ma
    // il using non deve fidarsi dello state: come riverifica pet_id per i
    // calcoli, degrada user_id al valore esistente quando quello submitato
    // non è membro del tenant booted (crafted request che aggiri la
    // validazione schema). La closure è estratta via ReflectionProperty su
    // CanCustomizeProcess::$using e invocata con le injection vendor
    // (data/record) — esattamente lo scenario difeso.
    $otherTenant = Tenant::factory()->create();
    $foreignGroomer = User::factory()->admin()->forTenant($otherTenant)->create();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->admin->id,
        'start_time' => now()->addDay()->setTime(10, 0),
        'end_time' => now()->addDay()->setTime(11, 0),
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    $editAction = Closure::bind(
        fn (AppointmentCalendar $calendar) => $calendar->cachedActions['edit'] ?? null,
        null,
        AppointmentCalendar::class,
    )($widget);
    assert($editAction instanceof EditAction);

    $using = (new ReflectionProperty($editAction, 'using'))->getValue($editAction);
    assert($using instanceof Closure);

    // Firma della closure using del widget (array $data, Model $record): la
    // posizione mappa le injection vendor (data/record) che evaluate usa.
    /** @var Closure(array<string, mixed>, Illuminate\Database\Eloquent\Model): void $using */
    $using([
        'user_id' => $foreignGroomer->id,
        'start_time' => $appointment->start_time->toDateTimeString(),
        'end_time' => $appointment->end_time->toDateTimeString(),
        'status' => $appointment->status->value,
    ], $appointment);

    expect($appointment->refresh()->user_id)->toBe($this->admin->id)
        ->and(Appointment::count())->toBe(1);
});
