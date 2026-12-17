<?php

declare(strict_types=1);

namespace App\Filament\Resources\Treatments\Pages;

use App\Filament\Resources\Treatments\TreatmentResource;
use App\Models\Treatment;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditTreatment extends EditRecord
{
    protected static string $resource = TreatmentResource::class;

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();

        assert($record instanceof Treatment);

        return TreatmentResource::recordTitle($record);
    }
}
