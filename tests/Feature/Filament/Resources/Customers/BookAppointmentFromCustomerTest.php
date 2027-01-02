<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Size;
use App\Filament\Resources\Customers\Actions\BookAppointment;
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
        ->assertNotified('Appuntamento prenotato');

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

test('a tampered same-tenant pair is rejected before any write', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $otherPet = Pet::factory()->create(['customer_id' => $other->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    // A same-tenant customer passes the form validations (the customer
    // field is disabled so not dehydrated; the pair customer B + pet of B
    // is consistent with the tampered state, so both selects accept it).
    // The write boundary is the service: the pet must belong to the
    // customer the appointment is booked for, so the pair is rejected
    // instead of storing a mismatched booking.
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->fillForm([
            'customer_id' => (string) $other->id,
            'pet_id' => (string) $otherPet->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->addHour()->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertNotified('Animale non valido');

    expect(Appointment::query()->count())->toBe(0);
});

test('the booking action requires the appointment create permission', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $otherTenant = Tenant::factory()->create();
    $outsider = User::factory()->admin()->forTenant($otherTenant)->create();

    // #332: the action-level gate IS the canonical booking gate now —
    // the page policies no longer decide it (the pin resolves the
    // AppointmentPolicy on every surface). The page membership middleware
    // still keeps non-members out, so this test can only observe the
    // hidden action through the policy predicate itself.
    bootFilamentPanelAs($this->admin, $this->tenant);
    expect(BookAppointment::make()->isAuthorized())->toBeTrue();

    bootFilamentPanelAs($outsider, $this->tenant);
    expect(BookAppointment::make()->isAuthorized())->toBeFalse();
});

test('the appointment form rejects a forged groomer of another tenant', function () {
    // #237: il Select del toelettatore filtra le opzioni al tenant SOLO in
    // UI — la regola groomerRule porta la stessa disciplina al livello
    // form (inline error), prima del service guard che resta l'ultimo
    // write boundary per le superfici che aggirano il form.
    $otherTenant = Tenant::factory()->create();
    $foreignGroomer = User::factory()->admin()->forTenant($otherTenant)->create();

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->fillForm([
            'user_id' => (string) $foreignGroomer->id,
            'start_time' => $start->format('Y-m-d H:i'),
            'end_time' => $start->copy()->addHour()->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['user_id']);

    expect(Appointment::query()->count())->toBe(0);
});

test('the groomer field keeps its dedicated tenant rule pinned', function () {
    // #237: pin del meccanismo — la in-rule implicita del Select cavalca
    // le options e SPARIREBBE se le options cambiassero (es. migrazione a
    // getOptionLabelUsing: il vendor getInValidationRuleValues ritorna null
    // quando la label lookup riesce) o se il vendor muovesse la rule. La
    // groomerRule è lo strato che resta: questo test fallisce se qualcuno
    // perde silenziosamente ->rule(...) sul campo.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->mountAction('create')
        ->assertFormFieldExists('user_id', function (Select $field): bool {
            return collect($field->getValidationRules())
                ->contains(fn ($rule): bool => $rule instanceof Closure);
        });
});
