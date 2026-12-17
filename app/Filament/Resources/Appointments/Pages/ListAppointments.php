<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Pages;

use App\Filament\Resources\Appointments\AppointmentResource;
use Filament\Resources\Pages\ListRecords;

class ListAppointments extends ListRecords
{
    protected static string $resource = AppointmentResource::class;

    protected function getHeaderActions(): array
    {
        // La creazione vive nel calendario (gesto sullo slot) e nel wizard
        // "prima visita": la lista è una superficie di ritrovamento (#261),
        // non un secondo punto di creazione.
        return [];
    }
}
