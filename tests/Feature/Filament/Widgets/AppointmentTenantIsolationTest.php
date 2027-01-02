<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppointmentBookingService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->otherTenant = Tenant::factory()->create();

    $otherCustomer = Customer::factory()->create(['tenant_id' => $this->otherTenant->id]);

    $this->foreignPet = Pet::factory()->create([
        'customer_id' => $otherCustomer->id,
        'tenant_id' => $this->otherTenant->id,
        'name' => 'CaneDiUnAltroTenant',
    ]);

    $this->foreignService = Service::factory()->create([
        'tenant_id' => $this->otherTenant->id,
        'name' => 'ServizioDiUnAltroTenant',
    ]);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    $this->ownService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name' => 'ServizioNostro',
    ]);

    $this->appointment = Appointment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'pet_id' => $this->pet->id,
    ]);
});

/**
 * Boots the panel as the current tenant, then deactivates the implicit
 * panel tenancy global scope. What remains in force is only the explicit
 * tenant scoping the app owns — the guarantee these tests pin, simulating
 * the same lookups running outside panel context (queue, console) or a
 * future change in Filament's scoping mechanics.
 */
function bootPanelWithoutImplicitTenancyScope(User $admin, Tenant $tenant): void
{
    bootFilamentPanelAs($admin, $tenant);

    Filament::setCurrentPanel(null);
}

test('scope deactivation harness actually disables the implicit tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    // If a Filament upgrade ever changes how the tenancy scope activates,
    // this sentinel fails and flags that the isolation drivers below may
    // be passing vacuously.
    expect(Pet::find($this->foreignPet->id))->not->toBeNull();
});

test('appointment form pet lookup ignores foreign pets without the panel tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    $petFor = Closure::bind(
        fn ($petId) => AppointmentForm::pet($petId),
        null,
        AppointmentForm::class,
    );

    expect($petFor($this->foreignPet->id))->toBeNull()
        ->and($petFor($this->pet->id)?->id)->toBe($this->pet->id);
});

test('appointment form lookups fail closed without a tenant', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);
    Filament::setTenant(null);

    $petFor = Closure::bind(
        fn ($petId) => AppointmentForm::pet($petId),
        null,
        AppointmentForm::class,
    );

    $summarize = Closure::bind(
        fn ($serviceIds, $petId) => AppointmentForm::summarizeServices($serviceIds, $petId),
        null,
        AppointmentForm::class,
    );

    expect($petFor($this->pet->id))->toBeNull()
        ->and($summarize([$this->ownService->id], null))->toBe('—');
});

test('price summary ignores foreign services without the panel tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    // The summary now resolves the pet before the math (#240): the same
    // guarantee moves to the new ?Pet signature.
    $summarize = Closure::bind(
        fn ($serviceIds, ?Pet $pet) => AppointmentForm::summarizeServices($serviceIds, $pet),
        null,
        AppointmentForm::class,
    );

    expect($summarize([$this->foreignService->id], null))->toBe('—')
        ->and($summarize([$this->ownService->id], $this->pet))->toContain('ServizioNostro')
        ->and($summarize([$this->ownService->id], $this->pet))->toContain('Totale');
});

test('service pruning keeps only compatible own-tenant services without the panel tenancy scope', function () {
    $shortCoatService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name' => 'ServizioCorto',
        'coat' => Coat::Short->value,
    ]);

    $longCoatService = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name' => 'ServizioLungo',
        'coat' => Coat::Long->value,
    ]);

    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    $compatibleIds = Closure::bind(
        fn ($serviceIds, $coat) => AppointmentForm::compatibleServiceIds($serviceIds, $coat),
        null,
        AppointmentForm::class,
    );

    $input = [$this->ownService->id, $shortCoatService->id, $longCoatService->id, $this->foreignService->id];

    expect($compatibleIds($input, Coat::Short))
        ->toBe([$this->ownService->id, $shortCoatService->id])
        ->and($compatibleIds($input, null))->toBe($input);
});

test('service sync ignores foreign services without the panel tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    // The sync moved from the calendar widget to the booking service (#232):
    // the tenant-scoping guarantee follows the code, the call is direct.
    app(AppointmentBookingService::class)->syncServicesWithPivotData($this->appointment, [$this->foreignService->id]);

    expect(DB::table('appointment_service')
        ->where('appointment_id', $this->appointment->id)
        ->where('service_id', $this->foreignService->id)
        ->exists())->toBeFalse();
});

test('end time calculation ignores foreign services without the panel tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    $start = now()->addDay()->setTime(10, 0)->toIso8601String();

    $end = app(AppointmentBookingService::class)->calculateEndTime($start, [$this->foreignService->id], null);

    expect($end->equalTo(Carbon::parse($start)))->toBeTrue();
});

test('drag and drop update skips foreign appointments', function () {
    $foreignAppointment = Appointment::factory()->create([
        'tenant_id' => $this->otherTenant->id,
        'customer_id' => $this->foreignPet->customer_id,
        'pet_id' => $this->foreignPet->id,
    ]);
    $originalStart = $foreignAppointment->start_time;
    $originalEnd = $foreignAppointment->end_time;

    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $updateRecord = Closure::bind(
        fn (AppointmentCalendar $calendar, $record) => $calendar->updateRecord(
            $record,
            now()->addDay(),
            now()->addDay()->addHour(),
            false,
        ),
        null,
        AppointmentCalendar::class,
    );

    $updateRecord($widget, $foreignAppointment);

    $stillForeign = Appointment::withoutGlobalScopes()->findOrFail($foreignAppointment->id);

    expect($stillForeign->start_time->equalTo($originalStart))->toBeTrue()
        ->and($stillForeign->end_time->equalTo($originalEnd))->toBeTrue();
});

test('inline customer creation assigns the panel tenant without the implicit tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    $createCustomer = Closure::bind(
        fn (array $data) => AppointmentForm::createCustomer($data),
        null,
        AppointmentForm::class,
    );

    $customer = $createCustomer([
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
        'email' => 'mario.rossi@example.com',
        'phone' => '+393331234567',
    ]);

    expect($customer->tenant_id)->toBe($this->tenant->id);
});

test('inline pet creation ignores a foreign customer without the implicit tenancy scope', function () {
    bootPanelWithoutImplicitTenancyScope($this->admin, $this->tenant);

    $ownCustomer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    $createPet = Closure::bind(
        fn (array $data, mixed $customerId) => AppointmentForm::createPet($data, $customerId),
        null,
        AppointmentForm::class,
    );

    $petData = [
        'name' => 'Fido',
        'species' => 'dog',
        'sex' => 'unknown',
        'size' => 'medium',
    ];

    $ownPet = $createPet($petData, $ownCustomer->id);

    expect($ownPet->tenant_id)->toBe($this->tenant->id)
        ->and($ownPet->customer_id)->toBe($ownCustomer->id);

    try {
        $createPet($petData, $this->foreignPet->customer_id);
        $this->fail('A pet for a foreign customer should not be created.');
    } catch (Halt) {
        // Fail closed: the customer must belong to the current tenant.
    }

    expect(Pet::count())->toBe(3); // foreign pet, beforeEach pet, inline pet
});

test('inline creation fails closed without a tenant', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);
    Filament::setTenant(null);

    $createCustomer = Closure::bind(
        fn (array $data) => AppointmentForm::createCustomer($data),
        null,
        AppointmentForm::class,
    );

    $createPet = Closure::bind(
        fn (array $data, mixed $customerId) => AppointmentForm::createPet($data, $customerId),
        null,
        AppointmentForm::class,
    );

    $customerData = [
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
        'email' => 'mario.rossi@example.com',
        'phone' => '+393331234567',
    ];

    try {
        $createCustomer($customerData);
        $this->fail('Customer creation should fail closed without a tenant.');
    } catch (Halt) {
    }

    try {
        $createPet([
            'name' => 'Fido',
            'species' => 'dog',
            'sex' => 'unknown',
            'size' => 'medium',
        ], $this->pet->customer_id);
        $this->fail('Pet creation should fail closed without a tenant.');
    } catch (Halt) {
    }

    expect(Customer::count())->toBe(2) // beforeEach own + other tenant
        ->and(Pet::count())->toBe(2); // foreign pet + beforeEach pet
});

test('status transitions skip foreign appointments but transition own records', function () {
    $foreignAppointment = Appointment::factory()->create([
        'tenant_id' => $this->otherTenant->id,
        'customer_id' => $this->foreignPet->customer_id,
        'pet_id' => $this->foreignPet->id,
        'status' => AppointmentStatus::Requested,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $transitionStatus = Closure::bind(
        fn (AppointmentCalendar $calendar, Appointment $record, AppointmentStatus $nextStatus) => $calendar->transitionStatus($record, $nextStatus),
        null,
        AppointmentCalendar::class,
    );

    $transitionStatus($widget, $foreignAppointment, AppointmentStatus::Confirmed);
    $transitionStatus($widget, $this->appointment, AppointmentStatus::Confirmed);

    expect(Appointment::withoutGlobalScopes()->findOrFail($foreignAppointment->id)->status)
        ->toBe(AppointmentStatus::Requested)
        ->and($this->appointment->refresh()->status)->toBe(AppointmentStatus::Confirmed);
});

test('the booking service rejects a groomer of another tenant', function () {
    // #237: il Select del toelettatore filtra le opzioni al tenant SOLO in
    // UI — lo stato non è validato e user_id è fillable: un user_id
    // forgiato di altro tenant passa la FK (users.id senza compositing
    // tenant) e persiste un riferimento cross-tenant renderizzato dagli
    // operatori. Il write boundary è il service, coerente col guard
    // pet↔customer che lo precede: notify, poi Halt prima di ogni write.
    // Il null resta ammesso: il toelettatore è opzionale.
    Notification::fake();

    $foreignGroomer = User::factory()->admin()->forTenant($this->otherTenant)->create();

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(fn () => app(AppointmentBookingService::class)->create([
        'customer_id' => $this->pet->customer_id,
        'pet_id' => $this->pet->id,
        'user_id' => $foreignGroomer->id,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'end_time' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
    ]))->toThrow(Halt::class);

    // Il ramo notify del guard: la toast vive sul mailbox per-container
    // (assertNotified statico monta da sé il componente Notifications).
    FilamentNotification::assertNotified('Toelettatore non valido');

    // Il beforeEach ha già un appuntamento: il rifiuto non ne aggiunge.
    expect(Appointment::count())->toBe(1);
});

test('the booking service accepts a groomer of the same tenant', function () {
    // #237: il caso legittimo richiesto dall'issue — il pin esclude che la
    // regola diventi troppo stretta (un over-blocking romperebbe ogni
    // booking con toelettatore).
    Notification::fake();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $appointment = app(AppointmentBookingService::class)->create([
        'customer_id' => $this->pet->customer_id,
        'pet_id' => $this->pet->id,
        'user_id' => $this->admin->id,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'end_time' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
    ]);

    expect($appointment->user_id)->toBe($this->admin->id)
        // Anche qui il beforeEach ne ha già uno: il create aggiunge.
        ->and(Appointment::count())->toBe(2);
});

test('the booking service accepts a null groomer', function () {
    // #237: il toelettatore è opzionale nel form — il null deve restare
    // ammesso lungo tutto il percorso di salvataggio.
    Notification::fake();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $appointment = app(AppointmentBookingService::class)->create([
        'customer_id' => $this->pet->customer_id,
        'pet_id' => $this->pet->id,
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'end_time' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
    ]);

    expect($appointment->user_id)->toBeNull()
        // Anche qui il beforeEach ne ha già uno: il create aggiunge.
        ->and(Appointment::count())->toBe(2);
});
