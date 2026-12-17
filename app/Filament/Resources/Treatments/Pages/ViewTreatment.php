<?php

declare(strict_types=1);

namespace App\Filament\Resources\Treatments\Pages;

use App\Filament\Resources\Treatments\TreatmentResource;
use App\Models\Treatment;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class ViewTreatment extends ViewRecord
{
    protected static string $resource = TreatmentResource::class;

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();

        assert($record instanceof Treatment);

        return TreatmentResource::recordTitle($record);
    }

    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load(['appointment.services', 'pet', 'customer']);
    }
}
