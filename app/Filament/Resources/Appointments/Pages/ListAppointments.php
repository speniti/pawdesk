<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Pages;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use Filament\Resources\Pages\ListRecords;

class ListAppointments extends ListRecords
{
    protected static string $resource = AppointmentResource::class;

    public function mount(): void
    {
        parent::mount();

        // La voce di navigazione "Richieste" (#267, ex bottone #265) arriva
        // con il query param: il filtro diventa lo stato iniziale della
        // tabella, e il hook booted del trait (che corre DOPO entrambi i
        // mount) legge la persistenza in sessione SOLO quando tableFilters
        // è null — quindi questo valore vince sempre e la voce non può
        // mentire.
        // Nota fedeltà: l'aggiro vale sulla LETTURA della sessione; la
        // SCRITTURA resta (il hook booted del vendor persiste incondizio-
        // natamente con persistFiltersInSession) — aprire il link salva
        // "status: Richiesto" nella propria sessione, che è il desiderato
        // per il flusso di triage. Senza parametro: sessione organica.
        if (request()->boolean('richieste')) {
            $this->tableFilters = [
                'status' => ['value' => AppointmentStatus::Requested->value],
            ];
        }
    }

    protected function getHeaderActions(): array
    {
        // La creazione vive nel calendario (gesto sullo slot) e nel wizard
        // "prima visita": la lista è una superficie di ritrovamento (#261),
        // non un secondo punto di creazione.
        return [];
    }
}
