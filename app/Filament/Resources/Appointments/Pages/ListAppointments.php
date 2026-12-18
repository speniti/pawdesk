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
        // Il bottone "Richieste" del calendario (#265) arriva con il query
        // param: il filtro diventa lo stato iniziale della tabella, e il
        // mount hook del trait (che corre DOPO il mount della classe) legge
        // la persistenza in sessione SOLO quando tableFilters è null —
        // quindi questo valore vince sempre e il bottone non può mentire.
        // Senza parametro comportamento invariato (sessione organica).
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
