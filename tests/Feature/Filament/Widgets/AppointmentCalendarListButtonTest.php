<?php

declare(strict_types=1);

use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Widgets\AppointmentCalendar;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the calendar registers the richieste button in the fullcalendar toolbar', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Il plugin renderizza il bottone solo quando l'azione compare sia in
    // customButtons che nel token headerToolbar (il click monta l'azione per
    // nome, vendor calendar.ts) — mancare uno dei due metà = bottone che
    // non appare.
    expect($options['customButtons'])
        ->toHaveKey('richieste')
        ->and($options['customButtons']['richieste']['text'])->toBe('Richieste')
        ->and($options['customButtons']['richieste']['hint'])->toBe('Appuntamenti in attesa di conferma')
        // Contratto dei chunk (ruling #265, follow-up utente): navigazione+
        // Oggi | Richieste | Nuovo cliente — i due task in chunk SEPARATI
        // (spazio = gruppo con gap e angoli propri; la virgola li compatterebbe
        // in un gruppo a bordi condivisi con gli spigoli vivi).
        ->and($options['headerToolbar']['right'])->toBe('prev,next,today richieste newCustomer')
        // Il bottone "Aggiorna" è stato rimosso (#265): il refetch è
        // coperto dal poll a metodo e dalle navigazioni di range.
        ->and($options['headerToolbar']['right'])->not->toContain('refresh');
});

test('the calendar no longer registers the refresh button', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // assertActionDoesNotExist è più stretto di mount+NotMounted: copre
    // anche una reintroduzione disabled o url-only dell'azione.
    Livewire::test(AppointmentCalendar::class)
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

test('the richieste button redirects to the queue', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Il JS del plugin monta l'azione per nome ($wire.mountAction): il
    // navigare DEVE passare dal closure ->action, un ->url() nudo non
    // viene mai seguito dal bottone custom. Il query param è il contratto
    // della coda onesta: ListAppointments::mount() lo converte in filtro
    // stato aggirando la sessione.
    Livewire::test(AppointmentCalendar::class)
        ->mountAction('richieste')
        ->assertRedirect(ListAppointments::getUrl(['richieste' => 1]));
});

test('the richieste button is not offered to operators who cannot view appointments', function () {
    // Admin senza membership del salone: viewAny nega (#92), quindi il
    // bottone non deve esistere e il chunk task deve ridursi dinamicamente
    // (token orfano = chip morta, vendor FullCalendar).
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Con entrambi i gate negati il vendor omette del tutto la chiave
    // customButtons (nessuna azione = nessun bottone): il cluster task
    // sparisce per intero, costruzione dinamica dei token. Le combinazioni
    // MISTE (canCreate true + viewAny false) sono oggi irraggiungibili: le
    // due policy condividono lo stesso predicato (isStaffOrAdmin +
    // isMemberOfCurrentTenant) — il builder per token le gestirebbe comunque.
    expect($options['customButtons'] ?? [])
        ->not->toHaveKey('richieste')
        ->and($options['headerToolbar']['right'])->toBe('prev,next,today');
});
