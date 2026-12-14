<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Resources\Customers\Actions\FirstVisitWizard;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->boot = fn () => bootFilamentPanelAs($this->admin, $this->tenant);

    $this->mountWizard = fn (): \Livewire\Features\SupportTesting\Testable => Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer');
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

    ($this->mountWizard)()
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
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Cliente, animale e appuntamento registrati');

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

test('the wizard creates only the customer when the other steps are left empty', function () {
    ($this->boot)();

    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Paolo',
            'last_name' => 'Neri',
            'phone' => '+39 333 333 3333',
            'notes' => 'solo anagrafica per ora',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Cliente registrato')
        // The list-surface branch of the action's after() hook: the table
        // must show the new record without a manual reload.
        ->assertDispatched('$refresh');

    $customer = Customer::query()->where('last_name', 'Neri')->first();

    expect($customer)
        ->not->toBeNull()
        ->notes->toBe('solo anagrafica per ora')
        ->and(Pet::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});

test('the wizard creates the pet without booking when the booking step is left empty', function () {
    ($this->boot)();

    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Elena',
            'last_name' => 'Fassi',
            'phone' => '+39 333 444 5555',
            'name' => 'Rex',
            'species' => Species::Dog->value,
            'size' => Size::Medium->value,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Cliente e animale registrati');

    $customer = Customer::query()->where('last_name', 'Fassi')->first();

    expect(Pet::query()->where('name', 'Rex')->first())
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->and(Appointment::query()->count())->toBe(0);
});

test('partial pet data is rejected before any record is written', function () {
    ($this->boot)();

    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Dario',
            'last_name' => 'Verdi',
            'phone' => '+39 333 666 7777',
            'name' => 'Rex',
            'size' => Size::Medium->value,
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['species']);

    expect(Customer::query()->where('last_name', 'Verdi')->first())->toBeNull()
        ->and(Pet::query()->count())->toBe(0);
});

test('selecting services without describing the pet is rejected before any write', function () {
    ($this->boot)();

    $service = Service::factory()->create(['tenant_id' => $this->tenant->id]);

    // Services are the animal's intent marker: with the pet step skipped,
    // the submission cannot pass — booking input must never be silently
    // dropped with the pet missing. This is a UI-impossible state, pinned
    // here for crafted requests.
    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Gino',
            'last_name' => 'Solari',
            'phone' => '+39 333 121 2121',
            'services' => [(string) $service->id],
            'start_time' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['name', 'species', 'size']);

    expect(Customer::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});

test('the wizard pre-filters the services by the coat chosen for the pet', function () {
    ($this->boot)();

    $longCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Long]);
    $neutralService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => null]);
    $shortCoatService = Service::factory()->create(['tenant_id' => $this->tenant->id, 'coat' => Coat::Short]);

    ($this->mountWizard)()
        ->fillForm(['coat' => Coat::Long->value])
        ->assertFormFieldExists('services', function (Select $field) use ($longCoatService, $neutralService, $shortCoatService) {
            $options = $field->getOptions();

            expect($options)->toHaveKey((string) $longCoatService->id)
                ->and($options)->toHaveKey((string) $neutralService->id)
                ->and($options)->not->toHaveKey((string) $shortCoatService->id);

            return true;
        });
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
    ($this->mountWizard)()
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
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $appointment = Appointment::query()->latest('id')->first();

    expect($appointment)
        ->not->toBeNull()
        ->end_time->format('H:i')->toBe('11:00');
});

test('the optional steps announce themselves as optional', function () {
    ($this->boot)();

    // The vendor wizard marks skippable steps server-side only (no visual
    // marker on the next button): the description is the visible contract
    // that the "solo anagrafica" outcome exists. This is the affordance the
    // product owner missed in the full-page implementation (rework ruling
    // on #240, 14/12/2026).
    $component = ($this->mountWizard)();

    /** @var Filament\Actions\Contracts\HasActions&Component $mountedPage */
    $mountedPage = $component->instance();
    $schemaName = $mountedPage->getMountedActionSchemaName();

    /** @var Filament\Schemas\Schema $mountedSchema */
    $mountedSchema = $mountedPage->{$schemaName};

    $steps = collect($mountedSchema->getFlatComponents(withHidden: true))
        ->filter(fn ($component): bool => $component instanceof Step)
        ->values();

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->getLabel())->toBe('Cliente')
        ->and($steps[0]->getDescription())->toBeNull()
        ->and($steps[1]->getLabel())->toBe('Animale')
        ->and($steps[1]->getDescription())->toBe('Facoltativo — puoi aggiungere l\'animale anche più tardi.')
        ->and($steps[2]->getLabel())->toBe('Prenotazione')
        ->and($steps[2]->getDescription())->toBe('Facoltativa — prenota subito la prima visita, oppure registra solo l\'anagrafica.');
});

test('the wizard action is offered to members and denied to non-members', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListCustomers::class)
        ->assertActionVisible('newCustomer');

    expect(FirstVisitWizard::make()->isAuthorized())->toBeTrue();

    $outsider = User::factory()->admin()->forTenant(Tenant::factory()->create())->create();

    // The action-level gate is defense in depth: the page surface already
    // requires the same staff-and-membership predicate, so a non-member
    // cannot reach the list to observe the hidden action end-to-end. The
    // wiring is pinned at the action itself — plain actions have no
    // automatic policy authorization (vendor CanBeAuthorized).
    bootFilamentPanelAs($outsider, $this->tenant);
    expect(FirstVisitWizard::make()->isAuthorized())->toBeFalse();
});

test('the wizard keeps the declared container and affordance copy', function () {
    // The slide-over XL container is part of the rework ruling (the
    // calendar stays visible behind the wizard, no redirect afterwards);
    // the description and the submit label carry the "everything is
    // optional" affordance. None of these are observable through the save
    // tests, so they are pinned at the action here.
    $wizard = FirstVisitWizard::make();

    expect($wizard->isModalSlideOver())->toBeTrue()
        ->and($wizard->getModalWidth())->toBe(Width::ExtraLarge)
        ->and($wizard->getModalDescription())->toBe('Registra il cliente e, se vuoi, l\'animale e la prima visita: ogni passaggio è facoltativo.')
        ->and($wizard->getModalSubmitActionLabel())->toBe('Registra');
});

test('the wizard saves into the tenant the operator is working in', function () {
    // Discriminative tenancy pin: Filament's default-tenant fallback is
    // Arr::first(getUserTenants) — the FIRST attached membership (vendor
    // FilamentManager::getUserDefaultTenant). The operator gets a second
    // membership and works in THAT one, so a regression that saved into
    // the user's default tenant instead of the current one would turn
    // this red — the other tests (single membership) cannot discriminate.
    $secondTenant = Tenant::factory()->create();
    $this->admin->tenants()->attach($secondTenant);

    // The discriminating power rests on the Filament default being the
    // first attached membership. No orderBy guards that order forever:
    // if it ever drifts, this precondition turns the test red instead of
    // leaving it silently non-discriminative.
    expect(filament()->getUserDefaultTenant($this->admin)->is($this->tenant))->toBeTrue();

    bootFilamentPanelAs($this->admin, $secondTenant);

    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Sole',
            'last_name' => 'Riva',
            'phone' => '+39 333 888 9999',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Riva')->first();

    expect($customer)
        ->not->toBeNull()
        ->tenant_id->toBe($secondTenant->id)
        ->tenant_id->not->toBe($this->tenant->id);
});

test('stray crafted state keys never reach the writes', function () {
    ($this->boot)();

    $otherTenant = Tenant::factory()->create();
    $foreignCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $foreignPet = Pet::factory()->create(['customer_id' => $foreignCustomer->id, 'tenant_id' => $otherTenant->id]);

    // Crafted request: the wizard state is stuffed with foreign ids the
    // schema does not own. The framework prunes non-owned keys from the
    // submitted state before the action closure receives them (vendor
    // pruneStateToMatchKeys), so this test pins the composite contract —
    // nothing forged under the action's data path can reach the writes
    // through the whole stack. The app-side allowlist alone is exercised
    // by the dedicated reflection test below.
    Livewire::test(ListCustomers::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Greta',
            'last_name' => 'Rossi',
            'phone' => '+39 333 999 1010',
            'name' => 'Nala',
            'species' => Species::Dog->value,
            'size' => Size::Small->value,
        ])
        ->set('mountedActions.0.data.tenant_id', $otherTenant->id)
        ->set('mountedActions.0.data.customer_id', $foreignCustomer->id)
        ->set('mountedActions.0.data.pet_id', $foreignPet->id)
        ->set('mountedActions.0.data.address', 'Via Forgiata 1')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Rossi')->first();
    $pet = Pet::query()->where('name', 'Nala')->first();

    expect($customer)
        ->not->toBeNull()
        ->tenant_id->toBe($this->tenant->id)
        ->id->not->toBe($foreignCustomer->id)
        ->address->toBeNull()
        ->and($pet)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id);
});

test('the save allowlist ignores stray keys even when they reach it', function () {
    ($this->boot)();

    $otherTenant = Tenant::factory()->create();
    $foreignCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

    // End-to-end, the framework drops non-owned keys before the closure
    // sees them, so the allowlists inside saveFirstVisit are the only
    // guard if the data path ever changes to bypass the schema (raw state
    // reads). This is the layer where the allowlist must discriminate: a
    // crafted payload with stray keys writes only the whitelisted fields
    // into freshly created, correctly tenanted records.
    $method = new ReflectionMethod(FirstVisitWizard::class, 'saveFirstVisit');

    [$customer, $pet] = $method->invoke(null, [
        'first_name' => 'Ilaria',
        'last_name' => 'Conte',
        'phone' => '+39 333 555 7070',
        'name' => 'Pippo',
        'species' => Species::Dog->value,
        'size' => Size::Small->value,
        'tenant_id' => $otherTenant->id,
        'customer_id' => $foreignCustomer->id,
        'pet_id' => 999999,
        'breed' => 'crafted',
        'health_notes' => 'crafted',
    ]);

    expect($customer)
        ->not->toBeNull()
        ->tenant_id->toBe($this->tenant->id)
        ->id->not->toBe($foreignCustomer->id)
        ->and($pet)
        ->not->toBeNull()
        ->customer_id->toBe($customer->id)
        ->tenant_id->toBe($this->tenant->id)
        ->breed->toBeNull()
        ->health_notes->toBeNull();
});

test('the edit page stays flat while the wizard lives in the action', function () {
    ($this->boot)();

    $editHtml = Livewire::test(EditCustomer::class, ['record' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id])
        ->html();

    expect(Str::contains($editHtml, 'Prenotazione'))->toBeFalse();
});
