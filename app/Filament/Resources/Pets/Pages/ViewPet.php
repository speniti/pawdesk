<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pets\Pages;

use App\Filament\Resources\Customers\Actions\BookAppointment;
use App\Filament\Resources\Pets\PetResource;
use App\Filament\Resources\Pets\Widgets\PetStats;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class ViewPet extends ViewRecord
{
    protected static string $resource = PetResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    protected function getHeaderActions(): array
    {
        // A primary, visible button (not folded into an action group):
        // the pet page concentrates what an operator checks before booking
        // — health and behaviour notes, appointment history — and callers
        // book "for Fido", not for the owner (#236). Mirror of the
        // customer page.
        return [
            BookAppointment::make(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [PetStats::class];
    }

    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load('customer');
    }
}
