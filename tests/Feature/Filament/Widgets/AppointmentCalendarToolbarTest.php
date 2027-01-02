<?php

declare(strict_types=1);

use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the calendar toolbar derives only the new customer task chunk', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Il plugin renderizza un bottone custom solo quando il task compare
    // sia in customButtons che nel token headerToolbar (il click monta
    // l'azione per nome, vendor calendar.ts). La coda "Richieste" (#265)
    // è uscita dal toolbar in #267: vive ora come voce di navigazione con
    // badge — la voce task resta solo il wizard "Nuovo cliente".
    // Contratto dei chunk (ruling #240/#265): navigazione+Oggi | Nuovo
    // cliente, chunk SEPARATI (spazio = gruppo con gap e angoli propri).
    expect($options['customButtons'])
        ->toHaveKey('newCustomer')
        ->not->toHaveKey('richieste')
        ->and($options['headerToolbar']['right'])->toBe('prev,next,today newCustomer')
        // Il bottone "Aggiorna" è stato rimosso (#265): il refetch è
        // coperto dal poll a metodo e dalle navigazioni di range.
        ->and($options['headerToolbar']['right'])->not->toContain('refresh');
});

test('the calendar no longer registers the richieste action', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // assertActionDoesNotExist è più stretto di mount+NotMounted: copre
    // anche una reintroduzione url-only dell'azione. La coda resta
    // raggiungibile dalla voce di navigazione (deep link ?richieste=1,
    // testato in AppointmentResourceNavigationTest e ListAppointmentsTest).
    Livewire::test(AppointmentCalendar::class)
        ->assertActionDoesNotExist('richieste')
        ->assertActionDoesNotExist('refresh');
});

test('the calendar polls refreshEvents every 30 seconds', function () {
    // Il contenitore del calendario è wire:ignore: il polling a re-render
    // non ricaricherebbe nulla (#265). Il poll a chiamata di metodo
    // dispatcha l'evento di refresh del plugin senza toccare la vista
    // (precedente nativo Filament: chart-widget.blade.php). Il refetch
    // EFFETTIVO (fixture esterna che appare senza interazioni, vista e
    // range invariati) è verificato da probe browser manuale (#265): la
    // stringa dell'attributo e il dispatch sono la parte copribile in Pest.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(AppointmentCalendar::class)
        ->assertSee('wire:poll.30s="refreshEvents"', escape: false)
        // Il nome nel markup non prova che il metodo esista: il dispatch
        // dell'evento che il plugin ascolta è il resto del contratto.
        ->call('refreshEvents')
        ->assertDispatched('filament-calendar--refresh');
});

test('the calendar offers no task chunk to operators gated off both capabilities', function () {
    // Admin senza membership del salone: viewAny nega (#92) e canCreate
    // nega (policy condividono lo stesso predicato, #92) — il chunk task
    // si riduce dinamicamente a zero (token orfano = chip morta, vendor
    // FullCalendar). Le combinazioni MISTE sono oggi irraggiungibili.
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    expect($options['customButtons'] ?? [])
        ->not->toHaveKey('richieste')
        ->not->toHaveKey('newCustomer')
        ->and($options['headerToolbar']['right'])->toBe('prev,next,today');
});

test('the first-visit wizard keeps the customer gate even without appointment-create', function () {
    // Ruling #240 (re-affermato da #332): la root capability del wizard è
    // CREARE IL CLIENTE — il pet e l'appuntamento ne sono conseguenze.
    // denyAppointmentCreateGate() simula il futuro utente "customer-create
    // ma non appointment-create". DUE pin distinti, perché le options del
    // widget NON consultano l'authorize (il plugin mappa solo nomi/label,
    // vendor Calendar::customButtons): il token toolbar segue il predicate
    // CustomerResource::canCreate() del widget, mentre assertActionVisible
    // attraversa isHidden → isAuthorized dell'AZIONE — un re-allineamento
    // dell'authorize del wizard alla appointment policy senza rifare il
    // ruling nasconderebbe l'azione e fallirebbe QUI.
    denyAppointmentCreateGate();

    bootFilamentPanelAs($this->admin, $this->tenant);

    $component = Livewire::test(AppointmentCalendar::class);
    $widget = $component->instance();
    assert($widget instanceof AppointmentCalendar);

    expect($widget->options['customButtons'])->toHaveKey('newCustomer')
        ->and($widget->options['headerToolbar']['right'])->toContain('newCustomer');

    // Il pin action-level del ruling: il bottone esiste E l'azione è
    // autorizzata con la sola customer policy.
    $component->assertActionVisible('newCustomer');
});
