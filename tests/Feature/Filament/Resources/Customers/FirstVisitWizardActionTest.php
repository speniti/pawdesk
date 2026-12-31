<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Resources\Customers\Actions\FirstVisitWizard;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();

    $this->boot = fn () => bootFilamentPanelAs($this->admin, $this->tenant);

    // Ruling 2 on #240 (14/12/2026): the calendar toolbar is the wizard's
    // single surface — the customers page records anagraphic data only.
    $this->mountWizard = fn (): \Livewire\Features\SupportTesting\Testable => Livewire::test(AppointmentCalendar::class)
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
        ->assertNotified('Cliente registrato');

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

test('the wizard saves the breed the customer pronounces', function () {
    // #276: nella prima telefonata la razza è dato volontato ("è un
    // barboncino") — il campo è opzionale e nessuna regola lo rende
    // interrogativo; il valore arriva dove l'operatore lo sente.
    ($this->boot)();

    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Sara',
            'last_name' => 'Conti',
            'phone' => '+39 333 000 1111',
            'name' => 'Leo',
            'species' => Species::Dog->value,
            'breed' => 'Barboncino',
            'size' => Size::Small->value,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Cliente e animale registrati');

    expect(Pet::query()->where('name', 'Leo')->first())
        ->not->toBeNull()
        ->breed->toBe('Barboncino');
});

test('the wizard rejects a breed longer than the column allows before any write', function () {
    // The schema is the only length guard on the real path (validated
    // before the data reaches the action, rollback on ValidationException):
    // this test is the proof that the guard fires (security review #276 M1).
    ($this->boot)();

    ($this->mountWizard)()
        ->fillForm([
            'first_name' => 'Nadia',
            'last_name' => 'Verdi',
            'phone' => '+39 333 000 2222',
            'name' => 'Onda',
            'species' => Species::Dog->value,
            'breed' => Str::repeat('a', 256),
            'size' => Size::Small->value,
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['breed']);

    expect(Pet::query()->where('name', 'Onda')->first())->toBeNull();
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
    // marker on the next button): the optionality is carried by the
    // in-step notices at the top of the optional steps' bodies — the
    // navigator stays uniform (icon + label, no descriptions: three
    // description columns overflow the slide-over and the mandatory
    // customer step cannot carry one). This is the affordance the product
    // owner missed in the full-page implementation (rework ruling on #240,
    // 14/12/2026; navigator cleanup per ui-designer consultation
    // 15/12/2026).
    $component = ($this->mountWizard)();

    /** @var Filament\Actions\Contracts\HasActions&Component $mountedWidget */
    $mountedWidget = $component->instance();
    $schemaName = $mountedWidget->getMountedActionSchemaName();

    /** @var Filament\Schemas\Schema $mountedSchema */
    $mountedSchema = $mountedWidget->{$schemaName};

    $flatComponents = $mountedSchema->getFlatComponents(withHidden: true);

    $steps = collect($flatComponents)
        ->filter(fn ($component): bool => $component instanceof Step)
        ->values();

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->getLabel())->toBe('Cliente')
        ->and($steps[0]->getDescription())->toBeNull()
        ->and($steps[1]->getLabel())->toBe('Pet')
        ->and($steps[1]->getDescription())->toBeNull()
        ->and($steps[2]->getLabel())->toBe('Prenotazione')
        ->and($steps[2]->getDescription())->toBeNull();

    // Sorted: the flat traversal order is an implementation detail of the
    // schema; the contract is which entries exist, not where they land.
    $notices = collect($flatComponents)
        ->filter(fn ($component): bool => $component instanceof TextEntry)
        ->keys()
        ->sort()
        ->values()
        ->all();

    expect($notices)->toBe(['booking_optional_notice', 'pet_optional_notice', 'price_summary']);
});

test('the wizard action requires the customer create permission', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(FirstVisitWizard::make()->isAuthorized())->toBeTrue();

    $outsider = User::factory()->admin()->forTenant(Tenant::factory()->create())->create();

    // The action-level gate is defense in depth: the calendar surface
    // already filters the toolbar button and the cached action by the same
    // predicate (CustomerResource::canCreate), so a non-member sees no
    // button and cannot mount the action at all. The wiring is pinned at
    // the action itself — plain actions have no automatic policy
    // authorization (vendor CanBeAuthorized).
    bootFilamentPanelAs($outsider, $this->tenant);
    expect(FirstVisitWizard::make()->isAuthorized())->toBeFalse();
});

test('the wizard keeps the declared container and affordance copy', function () {
    // The slide-over XL container is part of the rework ruling (the
    // calendar stays visible behind the wizard, no redirect afterwards).
    // No modal description on purpose (ui-designer consultation): the step
    // descriptions carry the optionality where the decision happens, and a
    // generic one would wrongly include the mandatory customer step. None
    // of these are observable through the save tests, so they are pinned
    // at the action here.
    $wizard = FirstVisitWizard::make();

    expect($wizard->isModalSlideOver())->toBeTrue()
        ->and($wizard->getModalWidth())->toBe(Width::ExtraLarge)
        ->and($wizard->getModalDescription())->toBeNull()
        ->and($wizard->getModalSubmitActionLabel())->toBe('Registra')
        // The tooltip is the differentiator from the customers page's
        // same-named plain form: the plugin maps it as the FullCalendar
        // custom button's hint (vendor customButtons()).
        ->and($wizard->getTooltip())->toBe('Registra anagrafica, animale e primo appuntamento — ultimi due facoltativi');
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

    Livewire::test(AppointmentCalendar::class)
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
    Livewire::test(AppointmentCalendar::class)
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

test('the geocoder structured state is stringified by the wizard save', function () {
    // Il guard del wizard (#279, AddressState::stringifyStructured) deve
    // stringificare lo state structured legittimo del geocoder: senza il
    // guard l'indirizzo selezionato viene droppato in silenzio (il craft
    // testato nel test precedente resta comunque uno skip).
    ($this->boot)();

    Livewire::test(AppointmentCalendar::class)
        ->mountAction('newCustomer')
        ->fillForm([
            'first_name' => 'Greta',
            'last_name' => 'Bianchi',
            'phone' => '+39 333 999 1010',
            'name' => 'Nala',
            'species' => Species::Dog->value,
            'size' => Size::Small->value,
        ])
        ->set('mountedActions.0.data.address', [
            'placeName' => 'Via Roma 1, 20121 Milano MI',
            'address' => 'Via Roma 1',
            'houseNumber' => '1',
            'street' => 'Via Roma',
            'postcode' => '20121',
            'place' => 'Milano',
            'region' => 'Lombardia',
            'country' => 'Italia',
            'coords' => [45, 9],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Bianchi')->first();

    expect($customer)->not->toBeNull()
        ->address->toBe('Via Roma 1, 20121 Milano MI');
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
    // into freshly created, correctly tenanted records. `breed` left the
    // stray set in #276 (legitimate field with its own save test above).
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
        ->health_notes->toBeNull();
});

test('the customers create page stays anagraphic-only while the wizard lives on the calendar', function () {
    ($this->boot)();

    // Ruling 2 on #240: the list surface creates customers with the plain
    // form. Three pins: no wizard step in the rendered chrome, no pet or
    // booking field in the form schema, and — the write contract — a save
    // from this page never produces a pet or an appointment, no matter
    // what stray state a crafted request stuffs into it.
    $component = Livewire::test(CreateCustomer::class);
    $createHtml = $component->html();

    expect(Str::contains($createHtml, 'Prenotazione'))->toBeFalse()
        ->and(Str::contains($createHtml, 'Pet'))->toBeFalse();

    $wizardKeys = [
        'name', 'species', 'breed', 'sex', 'date_of_birth', 'size', 'coat',
        'behavioral_notes', 'health_notes', 'start_time', 'end_time',
        'services', 'user_id', 'internal_notes',
    ];

    $page = $component->instance();
    assert($page instanceof CreateCustomer);

    $formKeys = array_keys($page->form->getFlatComponents(withHidden: true));

    expect(array_intersect($wizardKeys, $formKeys))->toBe([]);

    $component
        ->fillForm([
            'first_name' => 'Fabrizio',
            'last_name' => 'Costa',
            'phone' => '+39 333 121 5566',
        ])
        // A forged non-array address hits the page's crafted-request guard:
        // the save must go through without the address, like on the wizard.
        ->set('data.address', 'Via Forgiata 2')
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::query()->where('last_name', 'Costa')->first();

    expect($customer)
        ->not->toBeNull()
        ->address->toBeNull()
        ->and(Pet::query()->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0);
});
