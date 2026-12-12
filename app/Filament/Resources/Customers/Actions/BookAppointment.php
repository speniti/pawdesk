<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Models\Appointment;
use App\Models\Customer;
use App\Services\AppointmentBookingService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Books an appointment from the customer's own context: the record is the
 * customer, so the form only asks what the calendar create would ask about
 * the booking itself. The action name stays "create" on purpose — the
 * mounted schema's operation derives from it, which is what hides the
 * status field through its hiddenOn('create') in the shared form. The name
 * is therefore hardcoded and not a make() parameter.
 */
class BookAppointment extends Action
{
    // The name is load-bearing: the mounted schema's operation derives from
    // it, which is what hides the status field through hiddenOn('create').
    // Any other value would silently show the status field, so it is pinned
    // (the ?string parameter only preserves the parent's signature).
    public static function make(?string $name = 'create'): static
    {
        if ($name !== 'create') {
            throw new InvalidArgumentException('Il nome dell\'azione Prenota deve restare "create".');
        }

        return parent::make('create')
            ->label('Prenota')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalHeading('Nuovo appuntamento')
            ->modalSubmitActionLabel('Prenota')
            ->slideOver()
            ->modalWidth(Width::ExtraLarge)
            // Plain actions have no automatic policy authorization in
            // Filament (vendor CanBeAuthorized: the default allows
            // everyone) — the calendar toolbar gates its create through
            // the resource, so this surface must gate itself the same way.
            ->authorize('create', Appointment::class)
            ->visible(fn (?Customer $record): bool => $record !== null)
            // The appointment form is the single source of truth for the
            // booking fields: configuring the framework-prepared schema
            // (not replacing it) keeps the operation, the state path and
            // the model intact.
            ->schema(function (Schema $schema, ?Customer $record): Schema {
                // The schema model is pinned to the appointment: left to its
                // own resolution it would pick the page's customer record,
                // and the shared form's customer relationship select would
                // look for customer() on Customer itself. The model() call
                // goes here and not on the action on purpose — an explicit
                // action model would null the customer record for being the
                // wrong type (vendor ensureCorrectRecordType), and the
                // closures below would lose the booking target.
                $schema->model(Appointment::class);

                $configured = AppointmentForm::configure($schema);

                // The booking is bound to this customer: a select that
                // could still be edited would lie about where the booking
                // lands. Disabled fields are not dehydrated (vendor
                // CanBeDisabled sets saved(false)), so the state of this
                // field never reaches the service: the customer in the
                // action below is the only source.
                $configured->getComponentByStatePath('customer_id')?->disabled();

                return $configured;
            })
            // An explicit fill skips the field defaults (vendor fill():
            // defaults only hydrate a null fill), so the start is filled
            // here with the same minute precision the calendar uses.
            ->mountUsing(function (Schema $schema, ?Customer $record): void {
                $schema->fill([
                    'customer_id' => $record?->getKey(),
                    'start_time' => Carbon::now()->format('Y-m-d H:i'),
                ]);
            })
            ->action(function (array $data, ?Customer $record): void {
                $appointment = app(AppointmentBookingService::class)->create([
                    ...$data,
                    // The record is the authority: the prefilled select is
                    // convenience, never the source of the booking target.
                    'customer_id' => $record?->getKey(),
                ]);

                Notification::make()
                    ->success()
                    ->title('Appuntamento prenotato')
                    ->body($appointment->start_time->format('d/m/Y H:i').' — '.$appointment->pet?->name)
                    ->send();
            });
    }
}
