<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments;

use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Appointments\Tables\AppointmentsTable;
use App\Models\Appointment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class AppointmentResource extends Resource
{
    protected static bool $isScopedToTenant = true;

    protected static ?string $model = Appointment::class;

    protected static ?string $modelLabel = 'Appuntamento';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 40;

    protected static ?string $pluralModelLabel = 'Appuntamenti';

    // Il calendario resta la superficie principale (#261): la lista esiste
    // per ritrovamento e coda Richiesto, raggiungibile dal bottone del
    // calendario e da URL diretto — nessuna voce di navigazione.
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return AppointmentForm::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAppointments::route('/'),
        ];
    }

    public static function table(Table $table): Table
    {
        return AppointmentsTable::configure($table);
    }
}
