<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->boot = fn () => bootFilamentPanelAs($this->admin, $this->tenant);
});

test('the first visit wizard completes customer, pet and booking in one save', function () {
    ($this->boot)();

    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'base_price' => 5000,
        'duration_minutes' => 60,
        'variations' => [
            ['size' => 'small', 'coat' => 'short', 'price' => 3500, 'duration_minutes' => 75],
        ],
    ]);
    $start = now()->addDay()->setTime(10, 0);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Marina',
            'last_name' => 'Conti',
            'email' => 'marina.conti@example.com',
            'phone' => '+39 333 111 2222',
            'name' => 'Fido',
            'species' => Species::Dog->value,
            'size' => Size::Small->value,
            'coat' => Coat::Short->value,
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('email', 'marina.conti@example.com')->first();

    expect($customer)
        ->not->toBeNull()
        ->first_name->toBe('Marina')
        ->tenant_id->toBe($this->tenant->id);

    $pet = Pet::query()->where('name', 'Fido')->first();

    expect($pet)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->coat->toBe(Coat::Short);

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

test('the wizard redirects to the calendar dashboard after the save', function () {
    // A multi-tenant operator: the default tenant (the first one Filament
    // would fall back to) is deliberately NOT the one the wizard saves
    // into, so the assertion discriminates the pinned current-tenant URL
    // from the no-argument fallback.
    $otherTenant = Tenant::factory()->create();
    $this->admin->tenants()->attach($otherTenant);

    bootFilamentPanelAs($this->admin, $otherTenant);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Sole',
            'last_name' => 'Riva',
            'phone' => '+39 333 888 9999',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(filament()->getUrl($otherTenant));
});

test('the wizard creates only the customer when the other steps are skipped', function () {
    ($this->boot)();

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone' => '+39 333 333 3333',
            'notes' => 'solo anagrafica per ora',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Neri')->first();

    expect($customer)
        ->not->toBeNull()
        ->notes->toBe('solo anagrafica per ora')
        ->and(Pet::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});

test('the wizard creates the pet without booking when the booking step is skipped', function () {
    ($this->boot)();

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Elena',
            'last_name' => 'Fassi',
            'phone' => '+39 333 444 5555',
            'name' => 'Rex',
            'species' => Species::Dog->value,
            'size' => Size::Medium->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Fassi')->first();

    expect(Pet::query()->where('name', 'Rex')->first())
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->and(Appointment::query()->count())->toBe(0);
});

test('partial pet data is rejected before any record is written', function () {
    ($this->boot)();

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Dario',
            'last_name' => 'Verdi',
            'phone' => '+39 333 666 7777',
            'name' => 'Rex',
            'size' => Size::Medium->value,
        ])
        ->call('create')
        ->assertHasFormErrors(['species']);

    expect(Customer::query()->where('last_name', 'Verdi')->first())->toBeNull()
        ->and(Pet::query()->count())->toBe(0);
});

test('the wizard pre-filters the services by the coat chosen for the pet', function () {
    ($this->boot)();

    $longCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Long]);
    $neutralService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => null]);
    $shortCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Short]);

    Livewire::test(CreateCustomer::class)
        ->fillForm(['coat' => Coat::Long->value])
        ->assertFormFieldExists('services', function (Select $field) use ($longCoatService, $neutralService, $shortCoatService) {
            $options = $field->getOptions();

            expect($options)->toHaveKey((string) $longCoatService->id)
                ->and($options)->toHaveKey((string) $neutralService->id)
                ->and($options)->not->toHaveKey((string) $shortCoatService->id);

            return true;
        });
});

test('the wizard steps exist and the edit page stays flat', function () {
    ($this->boot)();

    Livewire::test(CreateCustomer::class)
        ->assertSee('Cliente')
        ->assertSee('Animale')
        ->assertSee('Prenotazione');

    $editHtml = Livewire::test(EditCustomer::class, ['record' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id])
        ->html();

    expect(Str::contains($editHtml, 'Prenotazione'))->toBeFalse();
});

test('selecting services without describing the pet is rejected before any write', function () {
    ($this->boot)();

    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    // Services are the animal's intent marker: with the pet step skipped,
    // the submission cannot pass — booking input must never be silently
    // dropped with the pet missing. This is a UI-impossible state, pinned
    // here for crafted requests.
    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Gino',
            'last_name' => 'Solari',
            'phone' => '+39 333 121 2121',
            'services' => [(string) $service->id],
            'start_time' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
        ])
        ->call('create')
        ->assertHasFormErrors(['name', 'species', 'size']);

    expect(Customer::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});

test('a manually edited end time is discarded in favor of the computed one', function () {
    ($this->boot)();

    $service = Service::factory()->create([
        'tenant_id' => $this->tenant->id,
        'duration_minutes' => 60,
    ]);
    $start = now()->addDay()->setTime(10, 0);

    // The end time is display-only in the wizard: neither dehydrated nor
    // validated. The crafted value deliberately violates the
    // afterOrEqual(start) rule a hydrated field would carry — without the
    // validatedWhenNotDehydrated(false) contract the submission would be
    // rejected with a form error instead of saving with the computed end.
    // (The persisted value itself is service-computed by construction, so
    // dehydrated(false) alone is not observable through the record.)
    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'first_name' => 'Lidia',
            'last_name' => 'Mori',
            'phone' => '+39 333 555 6666',
            'name' => 'Rex',
            'species' => Species::Dog->value,
            'size' => Size::Small->value,
            'end_time' => $start->copy()->subHours(5)->format('Y-m-d H:i'),
            'start_time' => $start->format('Y-m-d H:i'),
            'services' => [(string) $service->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->end_time->format('H:i')->toBe('11:00');
});
