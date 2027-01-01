<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    // Pin the clock mid-year: le date dei fixture sono letterali e il sort
    // di default è sulle date — senza pin il default now()->addDays() della
    // factory attraverserebbe l'anno al cambio reale.
    Carbon::setTestNow('2026-06-15 10:00');

    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
    $this->staff = User::factory()->forTenant($this->tenant)->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

function listAppointment(Tenant $tenant, array $attributes = []): Appointment
{
    return Appointment::factory()->forTenant($tenant)->create($attributes);
}

test('staff and admin can access the appointments list', function (User $user) {
    actingAs($user);
    bootFilamentPanel($this->tenant);

    Livewire::test(ListAppointments::class)->assertOk();
})->with([
    'admin' => fn () => test()->admin,
    'staff' => fn () => test()->staff,
]);

test('an admin outside the tenant cannot access the appointments list', function () {
    $otherAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($otherAdmin, $this->tenant);

    // La policy viewAny richiede la membership del salone corrente (#92):
    // il gate è 403 per ruolo/contesto, non 404 da mount.
    Livewire::test(ListAppointments::class)->assertStatus(403);
});

test('the list shows only the current tenant appointments', function () {
    $local = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-20 09:00:00')]);
    $foreignTenant = Tenant::factory()->create();
    $foreign = listAppointment($foreignTenant, ['start_time' => Carbon::parse('2026-06-21 09:00:00')]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->assertCanSeeTableRecords([$local])
        ->assertCanNotSeeTableRecords([$foreign]);
});

test('the list shows the most recent appointment first', function () {
    $oldest = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-05-01 09:00:00')]);
    $newest = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-20 09:00:00')]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->assertCanSeeTableRecords([$newest, $oldest], inOrder: true);
});

test('the status column renders the enum labels as badges', function () {
    listAppointment($this->tenant, ['status' => AppointmentStatus::Requested]);
    listAppointment($this->tenant, ['status' => AppointmentStatus::Confirmed]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->assertOk()
        ->assertSeeText('Richiesto')
        ->assertSeeText('Confermato');
});

test('the status filter narrows the list', function () {
    $requested = listAppointment($this->tenant, ['status' => AppointmentStatus::Requested]);
    $confirmed = listAppointment($this->tenant, ['status' => AppointmentStatus::Confirmed]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Flusso browser-equivalente: i filtri sono DEFERRED di default in
    // v5.12 — l'utente scrive in tableDeferredFilters e applica col
    // bottone. Il helper filterTable() scrive direttamente tableFilters e
    // l'interazione con la sincronizzazione dei form deferred annida lo
    // stato (value = ['value' => …]) facendo crashare l'indicatore nel
    // render di test: path reale dell'utente è questo.
    Livewire::test(ListAppointments::class)
        ->set('tableDeferredFilters.status', ['value' => AppointmentStatus::Requested->value])
        ->call('applyTableFilters')
        ->assertCanSeeTableRecords([$requested])
        ->assertCanNotSeeTableRecords([$confirmed]);
});

test('the period filter narrows the list with either bound', function (array $data, Appointment $expected, Appointment $other) {
    // filterTable() qui è sicuro: è un Filter custom, fuori dal path
    // SelectFilter/deferred che annida lo stato (vedi il test status filter
    // qui sotto per il perché del flusso browser-equivalente).
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->filterTable('periodo', data: $data)
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other]);
})->with([
    'range' => fn () => [
        ['dal' => '2026-06-01', 'al' => '2026-06-30'],
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-10 09:00:00')]),
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-07-10 09:00:00')]),
    ],
    'solo dal' => fn () => [
        ['dal' => '2026-07-01'],
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-07-10 09:00:00')]),
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-10 09:00:00')]),
    ],
    'solo al' => fn () => [
        ['al' => '2026-05-31'],
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-05-10 09:00:00')]),
        listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-10 09:00:00')]),
    ],
]);

test('a malformed period bound is ignored without a 500', function (array $data, string $expectedDate, string $otherDate, string $indicator, ?string $forged) {
    // #263: lo state del filtro è input forgiabile (vendor lo passa RAW
    // alle closure) — il bound non interpretabile degrada e viene ignorato
    // come un vuoto, quello legittimo continua a filtrare, l'indicatore
    // mostra solo i bound validi.
    bootFilamentPanelAs($this->admin, $this->tenant);

    $expected = listAppointment($this->tenant, ['start_time' => Carbon::parse($expectedDate)]);
    $other = listAppointment($this->tenant, ['start_time' => Carbon::parse($otherDate)]);

    $component = Livewire::test(ListAppointments::class)
        ->filterTable('periodo', data: $data)
        ->assertSee($indicator);

    // Pin negativo (re-review test #263): il bound forgiato non deve mai
    // comparire nella pagina — né come indicatore, né in un value del form.
    if ($forged !== null) {
        $component->assertDontSee($forged);
    }

    $component
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other]);
})->with([
    // La direzione dei dati rispetta la semantica dei bound: "dal" nasconde
    // i record PRIMA del bound, "al" quelli DOPO — un caso con il record
    // "other" dalla parte sbagliata asserirebbe l'impossibile.
    'dal malformato, al valido' => fn () => [
        ['dal' => '99-99-9999', 'al' => '2026-06-30'],
        '2026-06-10 09:00:00',
        '2026-07-10 09:00:00',
        'Al 30/06/2026',
        '99-99-9999',
    ],
    'al malformato, dal valido' => fn () => [
        ['dal' => '2026-07-01', 'al' => 'not-a-date'],
        '2026-07-10 09:00:00',
        '2026-06-10 09:00:00',
        'Dal 01/07/2026',
        'not-a-date',
    ],
    'bound array forgiato, al valido' => fn () => [
        // Vettore array: intercettato dalla guardia is_string di PeriodBound,
        // mai dal catch — il catch su Throwable resta secondo strato (difesa
        // per future mutazioni dello state).
        ['dal' => ['2026-06-01'], 'al' => '2026-06-30'],
        '2026-06-10 09:00:00',
        '2026-07-10 09:00:00',
        'Al 30/06/2026',
        // Il vettore non è una stringa: nessun pin negativo su un valore.
        null,
    ],
]);

test('the period filter with only malformed bounds stays inactive', function () {
    $june = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-10 09:00:00')]);
    $july = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-07-10 09:00:00')]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Stesso esito del ramo blank(): nessun bound sopravvive, il filtro si
    // spegne e la lista resta completa — non una 500.
    Livewire::test(ListAppointments::class)
        ->filterTable('periodo', data: ['dal' => '99-99-9999', 'al' => '9999-99-99'])
        ->assertOk()
        ->assertCanSeeTableRecords([$june, $july]);
});

test('a persisted array bound survives the page load without a 500', function () {
    // #326: con persistFiltersInSession lo state forgiato resta in sessione
    // e al mount successivo il fill della form filtri attraversa
    // DateTimeStateCast::set() — col cast vendor un array lancia
    // ErrorException (concat) → 500 self-DoS; col picker fail-closed degrada
    // a null e il filtro si spegne.
    $june = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-06-10 09:00:00')]);
    $july = listAppointment($this->tenant, ['start_time' => Carbon::parse('2026-07-10 09:00:00')]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // 1) craft del filtro: persistFiltersInSession lo scrive in sessione.
    Livewire::test(ListAppointments::class)
        ->filterTable('periodo', data: ['dal' => ['2026-06-01'], 'al' => '2026-06-30'])
        ->assertOk();

    // 2) secondo mount: il fill con lo state persistito è il vettore. Il
    //    bound array degrada a null (filtro ignorato), quello legittimo
    //    continua a filtrare — assert più forte di "tutti visibili".
    Livewire::test(ListAppointments::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$june])
        ->assertCanNotSeeTableRecords([$july]);
});

test('the filter reset paths survive a crafted array bound without a 500', function () {
    // #326: i path di recupero (remove/reset) leggono lo state via cast
    // DateTimeStateCast::get() senza rete — il vettore array li 500ava
    // proprio quando l'operatore tentava di ripulire il filtro rotto.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->filterTable('periodo', data: ['dal' => ['2026-06-01'], 'al' => '2026-06-30'])
        ->call('removeTableFilters')
        ->assertOk()
        ->call('resetTableFiltersForm')
        ->assertOk();
});

test('the table searches by customer name', function () {
    $customer = Customer::factory()->for($this->tenant)->create(['last_name' => 'Ricercata']);
    $pet = Pet::factory()->for($this->tenant)->for($customer)->create();
    $target = listAppointment($this->tenant, ['customer_id' => $customer->id, 'pet_id' => $pet->id]);
    $other = listAppointment($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->searchTable('Ricercata')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other]);
});

test('the table searches by pet name', function () {
    $customer = Customer::factory()->for($this->tenant)->create();
    $pet = Pet::factory()->for($this->tenant)->for($customer)->create(['name' => 'Fidocercato']);
    $target = listAppointment($this->tenant, ['customer_id' => $customer->id, 'pet_id' => $pet->id]);
    $other = listAppointment($this->tenant);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListAppointments::class)
        ->searchTable('Fidocercato')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other]);
});

test('the list offers no create page while creation stays allowed elsewhere', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // La creazione vive nel calendario (gesto sullo slot) e nel wizard:
    // la lista è una superficie di ritrovamento, non di creazione. La
    // policy create resta permissiva — questo test impedisce di
    // "riparare" all'assenza della pagina con un deny in policy, che
    // romperebbe calendario e wizard.
    expect(AppointmentResource::getPages())
        ->toHaveKey('index')
        ->toHaveCount(1)
        ->and($this->admin->can('create', Appointment::class))->toBeTrue();
});

test('the richieste query param opens the queue filtered on requested', function () {
    $requested = listAppointment($this->tenant, ['status' => AppointmentStatus::Requested]);
    $confirmed = listAppointment($this->tenant, ['status' => AppointmentStatus::Confirmed]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // Il contratto della voce di navigazione "Richieste" (#267, ex bottone
    // del calendario): il query param deve produrre la coda OGNI volta,
    // anche quando i filtri in sessione direbbero altro — il mount della
    // pagina vince sulla persistenza.
    Livewire::withQueryParams(['richieste' => '1'])
        ->test(ListAppointments::class)
        ->assertCanSeeTableRecords([$requested])
        ->assertCanNotSeeTableRecords([$confirmed]);
});

test('the queue filter wins over session-persisted filters', function () {
    $requested = listAppointment($this->tenant, ['status' => AppointmentStatus::Requested]);
    $confirmed = listAppointment($this->tenant, ['status' => AppointmentStatus::Confirmed]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    // 1) L'operatore filtra organicamente: la persistenza in sessione
    //    (#251) deve continuare a funzionare senza il query param.
    Livewire::test(ListAppointments::class)
        ->set('tableDeferredFilters.status', ['value' => AppointmentStatus::Confirmed->value])
        ->call('applyTableFilters');

    Livewire::test(ListAppointments::class)
        ->assertCanSeeTableRecords([$confirmed])
        ->assertCanNotSeeTableRecords([$requested]);

    // 2) Le varianti falsy del parametro (0, false, stringhe arbitrarie)
    //    non attivano la coda: la sessione organica resta al comando.
    Livewire::withQueryParams(['richieste' => '0'])
        ->test(ListAppointments::class)
        ->assertCanSeeTableRecords([$confirmed])
        ->assertCanNotSeeTableRecords([$requested]);

    // 3) La voce di navigazione arriva con il query param: vince sulla
    //    sessione — mai una coda che mostra "Confermato".
    Livewire::withQueryParams(['richieste' => '1'])
        ->test(ListAppointments::class)
        ->assertCanSeeTableRecords([$requested])
        ->assertCanNotSeeTableRecords([$confirmed]);

    // 4) Comportamento documentato (fidelity note del mount): la scrittura
    //    in sessione del vendor è incondizionata, quindi la visita col
    //    param ha SALVATO la coda come filtro — la visita successiva senza
    //    parametro resta sulla coda finché l'operatore non cambia filtro
    //    (il badge removibile è l'escape).
    Livewire::test(ListAppointments::class)
        ->assertCanSeeTableRecords([$requested])
        ->assertCanNotSeeTableRecords([$confirmed]);
});
