<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Enums\Size;
use App\Filament\Resources\Customers\Actions\BookAppointment;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Pets\Pages\EditPet;
use App\Filament\Resources\Pets\Pages\ViewPet;
use App\Filament\Resources\Pets\RelationManagers\AppointmentsRelationManager;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the pet page books an appointment with pet and owner prefilled', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'size' => Size::Small,
        'coat' => Coat::Short,
    ]);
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

    Livewire::test(ViewPet::class, ['record' => $pet->id])
        ->mountAction('create')
        ->assertSchemaStateSet([
            'customer_id' => (string) $customer->id,
            'pet_id' => (string) $pet->id,
        ])
        ->fillForm([
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Appuntamento prenotato')
        ->assertDispatched('appointment-created');

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->pet_id->toBe($pet->id)
        ->tenant_id->toBe($this->tenant->id)
        ->status->toBe(AppointmentStatus::Requested)
        ->start_time->format('Y-m-d H:i')->toBe($start->format('Y-m-d H:i'))
        ->end_time->format('H:i')->toBe('11:15')
        ->and($appointment->services()->first()?->pivot->applied_price)->toBe(3500)
        ->and($appointment->services()->first()?->pivot->duration_minutes)->toBe(75);
});

test('the booking modal locks pet and owner and pre-filters the services', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'coat' => Coat::Long,
    ]);
    $longCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Long]);
    $neutralService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => null]);
    $shortCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Short]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // The slide-over header names the booking target; the modal content is
    // not part of the mounted page HTML, so the description is pinned at
    // the action boundary.
    expect(BookAppointment::make()->record($pet)->getModalDescription())
        ->toBe($pet->name.' — '.$customer->fullName)
        ->and(BookAppointment::make()->getModalDescription())->toBeNull();

    Livewire::test(ViewPet::class, ['record' => $pet->id])
        ->mountAction('create')
        ->assertFormFieldExists('customer_id', fn (Select $field) => $field->isDisabled())
        ->assertFormFieldExists('pet_id', fn (Select $field) => $field->isDisabled())
        ->assertFormFieldExists('status', fn (Select $field) => $field->isHidden())
        // The inline creation affordances must not survive the locked
        // context: booking from Fido's page books for Fido. On a disabled
        // select the create option action is not merely hidden — it is
        // stripped from the schema altogether.
        ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('pet_id'))
        ->assertFormFieldExists('services', function (Select $field) use ($longCoatService, $neutralService, $shortCoatService) {
            $options = $field->getOptions();

            expect($options)->toHaveKey((string) $longCoatService->id)
                ->and($options)->toHaveKey((string) $neutralService->id)
                ->and($options)->not->toHaveKey((string) $shortCoatService->id);

            return true;
        });
});

test('the locks survive the livewire requests that follow the mount', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // The schema closure re-evaluates on every request while the modal is
    // open (the services select is live()), while mountUsing runs only
    // once: a lock applied at mount would silently vanish from the second
    // request on — fields editable again, inline creation back. This
    // second request is where the regression this test pins used to live.
    Livewire::test(ViewPet::class, ['record' => $pet->id])
        ->mountAction('create')
        ->set('mountedActions.0.data.services', [(string) $service->id])
        ->assertFormFieldExists('customer_id', fn (Select $field) => $field->isDisabled())
        ->assertFormFieldExists('pet_id', fn (Select $field) => $field->isDisabled())
        ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('pet_id'));
});

test('the booking action does not exist outside the pet view page', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // The ruling keeps the booking entry point on the pet's view page
    // only: no booking affordance while editing the anagraphic.
    Livewire::test(EditPet::class, ['record' => $pet->id])
        ->assertActionDoesNotExist('create');
});

test('tampered identification state never moves the booking away from the pet record', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $otherPet = Pet::factory()->create(['customer_id' => $other->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(9, 0);

    // Both selects are disabled (schema lock) and therefore not dehydrated:
    // whatever the state carries, the action writes the record's pair — and
    // the service guard would reject any pair the record itself cannot
    // own. The state assertion keeps the test honest if a future vendor
    // ever stops filling disabled fields here.
    Livewire::test(ViewPet::class, ['record' => $pet->id])
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $other->id,
            'pet_id' => (string) $otherPet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->addHour()->format('Y-m-d H:i'),
        ])
        ->assertSchemaStateSet([
            'customer_id' => (string) $other->id,
            'pet_id' => (string) $otherPet->id,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->pet_id->toBe($pet->id)
        ->tenant_id->toBe($this->tenant->id);
});

test('the appointments relation manager refreshes when an appointment is booked', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // The relation manager is a separate Livewire component: without the
    // listener the table would stay stale after the booking, inviting a
    // duplicate creation. The dispatch mirrors what the booking action
    // fires: the appointment lands while the table is already mounted.
    $component = Livewire::test(AppointmentsRelationManager::class, [
        'ownerRecord' => $pet,
        'pageClass' => ViewPet::class,
    ]);

    $appointment = Appointment::factory()->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
        'tenant_id' => $this->tenant->id,
        'start_time' => now()->addDay(),
        'end_time' => now()->addDay()->addHour(),
    ]);

    $component
        ->dispatch('appointment-created')
        ->assertCanSeeTableRecords([$appointment]);
});

test('the booking gate follows the appointment policy, not the page record policy', function () {
    // #332: authorize('create', Appointment::class) is resolved by the
    // vendor with the ACTION RECORD prepended to the Gate arguments
    // (CanBeAuthorized::parseAuthorizationArguments, array_unshift): on
    // this page it gates PetPolicy::create, on customer pages
    // CustomerPolicy::create, on customers-table rows CustomerPolicy::
    // create for the row's record. The three predicates are identical
    // today and the link was only implicit: the pin to the
    // AppointmentPolicy makes it explicit. denyAppointmentCreateGate()
    // simulates the future "can create customers/pets but not
    // appointments" user (would need a third role in UserRole) by denying
    // ONLY the ability when the first Gate argument is the class string
    // Appointment::class — the pinned check passes the class; the wrong
    // one passes the record instance.
    denyAppointmentCreateGate();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Without the pin the action stays VISIBLE on every surface: the
    // record's policy (Pet or Customer) decides instead of the
    // appointment one — exactly the potential bypass of #332.
    // assertActionHidden, not DoesNotExist: the action stays registered
    // on the page (isHidden incorporates isAuthorized, vendor CanBeHidden)
    // — the gate hides, it does not unregister.
    Livewire::test(ViewPet::class, ['record' => $pet->id])
        ->assertActionHidden('create');

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->assertActionHidden('create');

    // The customers-table row action goes through the vendor's hasTable
    // visibility branch (per-row cache): the same hidden contract on the
    // last surface the panel round left unexercised.
    Livewire::test(ListCustomers::class)
        ->assertActionHidden(TestAction::make('create')->table($customer));
});

test('the booking write boundary refuses to create without the appointment permission', function () {
    // #335: the action-level authorize (#332) is the FIRST gate (render,
    // mount, call); the guard on top of the ->action() closure is the LAST
    // one before the write — a mirror of AppointmentCalendar::save() (#221):
    // if a vendor regression drops the upstream checks, the mount stays
    // client-invocable and this is the final barrier. The test reaches it
    // by bypassing the first gate: getActionFunction() is the vendor's
    // public accessor for the ->action() closure (injected with data/
    // record/livewire) — exactly the defended scenario.
    Notification::fake();

    denyAppointmentCreateGate();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(ViewPet::class, ['record' => $pet->id]);

    $closure = BookAppointment::make()->getActionFunction();
    assert($closure instanceof Closure);

    // Explicit end_time: without services the service does not compute it
    // and the column is NOT NULL — under the mutation (guard removed) the
    // test must die on the successful write, not on a QueryException.
    $data = [
        'start_time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        'end_time' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
    ];

    expect(fn () => $closure($data, $pet, $component->instance()))->toThrow(Halt::class);

    $component->assertNotified('Creazione non consentita');

    expect(Appointment::count())->toBe(0);
});

test('contextIds fails closed for records that are neither a customer nor a pet', function () {
    // #336: the historical fallback for foreign records returned
    // ['customer_id' => $record?->getKey()] — an arbitrary model's key
    // would land in the appointment's customer_id. Unreachable today
    // (visible() admits only Customer/Pet and the three registered
    // surfaces pass structurally fixed types), but the #332 pin makes the
    // authorize record-independent: a future surface registering this
    // action with a foreign record could write a bogus customer_id.
    // Explicit fail-closed instead of silent integrity loss.
    $contextIds = new ReflectionMethod(BookAppointment::class, 'contextIds');

    // A fully foreign model (the tenant) and null: neither may produce a
    // booking context.
    expect(fn () => $contextIds->invoke(null, $this->tenant))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $contextIds->invoke(null, null))
        ->toThrow(InvalidArgumentException::class);
});
