<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\User;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the navigation item labels the queue and deep links into it', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $item = AppointmentResource::getNavigationItems()[0];

    // Riconsultazione #267: la voce si chiama "Richieste" perché il badge
    // deve contare esattamente ciò che la destinazione mostra (congruenza
    // badge-contenuto). Il deep link ?richieste=1 è il contratto "coda
    // onesta" di #265: ListAppointments::mount() lo trasforma nel filtro
    // stato aggirando la persistenza in sessione.
    expect($item->getLabel())->toBe('Richieste')
        // Le firme divergono nel vendor: la PAGE prende ($parameters) e
        // delega col page name, il RESOURCE prende ($name, $parameters) —
        // il test confronta i due stile per stile.
        ->and($item->getUrl())->toBe(ListAppointments::getUrl(['richieste' => 1]))
        // Il confronto sopra è strutturale (stessa espressione del prod);
        // il contratto letterale del query param va pinnato a parte.
        ->and($item->getUrl())->toContain('richieste=1')
        // Il loop quotidiano vive in cima: tra Calendario (-2) e Clienti (10).
        ->and($item->getSort())->toBe(1);
});

test('the navigation item registers for users who can view appointments', function () {
    // La registrazione del vendor passa da shouldRegisterNavigation +
    // canAccess (HasNavigation.php:36-56): il flip #261→#267 della
    // proprietà è ciò che rende la voce visibile; canAccess (viewAny, #92)
    // la nasconde per chi non ha il permesso — stesso gate del bottone
    // toolbar che questa voce sostituisce.
    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::shouldRegisterNavigation())->toBeTrue()
        ->and(AppointmentResource::canAccess())->toBeTrue();
});

test('the navigation item is not offered to operators who cannot view appointments', function () {
    // Admin fuori dal salone: viewAny nega (#92) e la voce non raggiunge
    // mai la navigazione — la stessa garanzia che aveva il bottone.
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    expect(AppointmentResource::canAccess())->toBeFalse();
});

test('the navigation badge is hidden on an empty queue', function () {
    // filled('0') è TRUE (helpers.php) e il blade renderizza con
    // @if (filled($badge)): a coda vuota il valore DEVE essere null,
    // mai '0' né 0 — altrimenti il badge mostra uno zero permanente.
    // Nel RED questo test era già verde (il default vendor è null): è una
    // GUARDIA non-regressione, non la prova della feature.
    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadge())->toBeNull();
});

test('the navigation badge counts only the current tenant requested appointments', function () {
    // Le create PRIMA del boot del panel: il boot registra il hook tenancy
    // del vendor (observeTenancyModelCreation, BelongsToTenant.php:182-198)
    // che associate() il tenant corrente su OGNI create — un fixture
    // esterno creato dopo il boot finirebbe nel tenant attivo e il test
    // perderebbe il potere di discriminare lo scope. È il pattern dei test
    // di isolamento esistenti (ListAppointmentsTest).
    Appointment::factory()->forTenant($this->tenant)->count(2)->create(['status' => AppointmentStatus::Requested]);
    Appointment::factory()->forTenant($this->tenant)->create(['status' => AppointmentStatus::Confirmed]);
    $foreignTenant = Tenant::factory()->create();
    Appointment::factory()->forTenant($foreignTenant)->count(3)->create(['status' => AppointmentStatus::Requested]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadge())->toBe('2')
        // Il tooltip porta il numero esatto (il badge lo capita a 99+).
        ->and(AppointmentResource::getNavigationBadgeTooltip())->toBe('2 appuntamenti in attesa di conferma');
});

test('the navigation badge tooltip uses the singular for one request', function () {
    Appointment::factory()->forTenant($this->tenant)->create(['status' => AppointmentStatus::Requested]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadgeTooltip())->toBe('1 appuntamento in attesa di conferma');
});

test('the navigation badge caps the displayed count but the tooltip stays exact', function () {
    Appointment::factory()->forTenant($this->tenant)->count(100)->create(['status' => AppointmentStatus::Requested]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadge())->toBe('99+')
        // Il cap protegge il layout della sidebar, non l'informazione.
        ->and(AppointmentResource::getNavigationBadgeTooltip())->toBe('100 appuntamenti in attesa di conferma');
});

test('the navigation badge keeps the exact numeric value at the 99 boundary', function () {
    // Il bordo del cap: 99 è ancora nel ramo default del match — il badge
    // resta numerico, il "99+" inizia a 100.
    Appointment::factory()->forTenant($this->tenant)->count(99)->create(['status' => AppointmentStatus::Requested]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadge())->toBe('99')
        ->and(AppointmentResource::getNavigationBadgeTooltip())->toBe('99 appuntamenti in attesa di conferma');
});

test('the navigation badge uses the requested status color', function () {
    // Gray = il colore di "Richiesto" sulla griglia: il badge eredita
    // l'identità cromatica della coda (riconsultazione #267 — warning
    // collide con "In corso", primary con l'accent Amber, danger è il
    // rosso di Annullato/Non presentato).
    Appointment::factory()->forTenant($this->tenant)->create(['status' => AppointmentStatus::Requested]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    expect(AppointmentResource::getNavigationBadgeColor())->toBe('gray');
});
