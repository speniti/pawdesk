<?php

declare(strict_types=1);

use App\Enums\Size;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the customer page books an appointment with the record prefilled', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
        'size' => Size::Small,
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

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->assertSchemaStateSet(['customer_id' => (string) $customer->id])
        ->fillForm([
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->start_time->format('H:i')->toBe('10:00')
        ->end_time->format('H:i')->toBe('11:15')
        ->and($appointment->services()->first()?->pivot->applied_price)->toBe(3500)
        ->and($appointment->services()->first()?->pivot->duration_minutes)->toBe(75);
});

test('the booking modal locks the customer and reuses the appointment form', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id, 'name' => 'Rex']);
    $otherCustomer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $otherPet = Pet::factory()->create(['customer_id' => $otherCustomer->id, 'tenant_id' => $this->tenant->id, 'name' => 'Fido']);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->assertFormFieldExists('customer_id', fn (Select $field) => $field->isDisabled())
        ->assertFormFieldExists('status', fn (Select $field) => $field->isHidden())
        ->assertFormFieldExists('pet_id', function (Select $field) use ($pet, $otherPet) {
            $options = $field->getOptions();

            expect($options)->toHaveKey((string) $pet->id)
                ->and($options)->not->toHaveKey((string) $otherPet->id);

            return true;
        });
});

test('the customers table books an appointment from the record action', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'duration_minutes' => 30,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(9, 0);

    Livewire::test(ListCustomers::class)
        ->mountAction(TestAction::make('create')->table($customer))
        ->assertSchemaStateSet(['customer_id' => (string) $customer->id])
        ->fillForm([
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->end_time->format('H:i')->toBe('09:30');
});

test('an inconsistent customer and pet pair is rejected by the form', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $otherTenant = Tenant::factory()->create();
    $foreign = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    // The pet options follow the (tampered) customer state: with a forged
    // customer the record's own pet is no longer among the options, and
    // the select rejects the pair before any write.
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $foreign->id,
            'pet_id' => (string) $pet->id,
            'start_time' => $start->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['pet_id']);

    expect(Appointment::query()->count())->toBe(0);
});

test('a tampered customer in the form state never moves the booking away from the record', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $otherPet = Pet::factory()->create(['customer_id' => $other->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    // A same-tenant customer passes the form validations (exists within
    // the tenant scope, its own pet among the options): the action must
    // still write the record's customer, never the state's.
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $other->id,
            'pet_id' => (string) $otherPet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->addHour()->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id);
});
