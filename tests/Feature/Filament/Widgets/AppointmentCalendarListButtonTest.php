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

test('the calendar registers the list button in the fullcalendar toolbar', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    // Stessa disciplina del bottone "Nuovo cliente": il plugin renderizza
    // il bottone solo quando l'azione compare sia in customButtons che nel
    // token headerToolbar (il click monta l'azione per nome, vendor
    // calendar.ts) — mancare uno dei due metà = bottone che non appare.
    expect($options['customButtons'])
        ->toHaveKey('list')
        ->and($options['customButtons']['list']['text'])->toBe('Vedi elenco')
        ->and($options['headerToolbar']['right'])->toContain('list');
});

test('the list button redirects to the appointments list', function () {
    bootFilamentPanelAs($this->admin, $this->tenant);

    // Il JS del plugin monta l'azione per nome ($wire.mountAction): il
    // navigare DEVE passare dal closure ->action, un ->url() nudo non
    // viene mai seguito dal bottone custom.
    Livewire::test(AppointmentCalendar::class)
        ->mountAction('list')
        ->assertRedirect(ListAppointments::getUrl());
});

test('the list button is not offered to operators who cannot view appointments', function () {
    // Admin senza membership del salone: viewAny nega (#92), quindi il
    // bottone non deve esistere e il token deve sparire dalla toolbar
    // (token orfano = chip morta, vendor FullCalendar).
    $foreignAdmin = User::factory()->admin()->create();

    bootFilamentPanelAs($foreignAdmin, $this->tenant);

    $widget = Livewire::test(AppointmentCalendar::class)->instance();
    assert($widget instanceof AppointmentCalendar);

    $options = $widget->options;

    expect($options['customButtons'])->not->toHaveKey('list')
        // Confronto PER TOKEN (non substring): una substring ',list' non
        // vedrebbe un token orfano se 'list' fosse il primo della toolbar.
        ->and(explode(',', $options['headerToolbar']['right']))->not->toContain('list');
});
