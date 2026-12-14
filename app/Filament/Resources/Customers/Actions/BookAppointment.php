<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Services\AppointmentBookingService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Books an appointment from an identification context: the customer page
 * (the customer is prefilled, the pet is chosen) and the pet page (#236,
 * both pet and owner are prefilled). The record is the booking target: the
 * fields that identify it are prefilled and disabled, and the action
 * writes the record's ids no matter what the state carries — the service
 * guard rejects any pair the record itself cannot own.
 *
 * The action name stays "create" on purpose — the mounted schema's
 * operation derives from it, which is what hides the status field through
 * its hiddenOn('create') in the shared form. The name is therefore pinned
 * and validated (the ?string parameter only preserves the parent's
 * signature for LSP).
 */
class BookAppointment extends Action
{
    public static function make(?string $name = 'create'): static
    {
        if ($name !== 'create') {
            throw new InvalidArgumentException('Il nome dell\'azione Prenota deve restare "create".');
        }

        return parent::make('create')
            ->label('Prenota')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalHeading('Nuovo appuntamento')
            // On the pet page the booking target is readable right in the
            // slide-over header; the customer page keeps the plain heading.
            ->modalDescription(fn (?Model $record): ?string => $record instanceof Pet
                ? $record->name.' — '.$record->customer?->fullName
                : null)
            ->modalSubmitActionLabel('Prenota')
            ->slideOver()
            ->modalWidth(Width::ExtraLarge)
            // Plain actions have no automatic policy authorization in
            // Filament (vendor CanBeAuthorized: the default allows
            // everyone) — the calendar toolbar gates its create through
            // the resource, so this surface must gate itself the same way.
            ->authorize('create', Appointment::class)
            ->visible(fn (?Model $record): bool => $record instanceof Customer
                || $record instanceof Pet)
            // The appointment form is the single source of truth for the
            // booking fields: configuring the framework-prepared schema
            // (not replacing it) keeps the operation, the state path and
            // the model intact.
            ->schema(function (Schema $schema, ?Model $record): Schema {
                // The schema model is pinned to the appointment: left to its
                // own resolution it would pick the page's record (customer
                // or pet), and the shared form's customer relationship
                // select would look for customer() on it. The model() call
                // goes here and not on the action on purpose — an explicit
                // action model would null the record for being the wrong
                // type (vendor ensureCorrectRecordType), and the closures
                // below would lose the booking target.
                $schema->model(Appointment::class);

                return AppointmentForm::configure($schema);
            })
            // An explicit fill skips the field defaults (vendor fill():
            // defaults only hydrate a null fill), so the start is filled
            // here with the same minute precision the calendar uses. The
            // context fields are locked here and not in the schema closure
            // on purpose: the schema may be evaluated before the action is
            // bound to the page's record, while mount always runs with it.
            // The lock happens after the fill: the pet select is invisible
            // while the customer state is empty, and an invisible component
            // is not reachable for the mutation. A select that could still
            // be edited would lie about where the booking lands — and
            // disabled fields are not dehydrated (vendor CanBeDisabled sets
            // saved(false)), so the state of these fields never reaches the
            // service: the context ids forced in the action below are the
            // only source.
            ->mountUsing(function (Schema $schema, ?Model $record): void {
                $schema->fill([
                    ...self::contextIds($record),
                    'start_time' => Carbon::now()->format('Y-m-d H:i'),
                ]);

                $schema->getComponentByStatePath('customer_id')?->disabled();

                if ($record instanceof Pet) {
                    $schema->getComponentByStatePath('pet_id')?->disabled();
                }
            })
            ->action(function (array $data, ?Model $record, Component $livewire): void {
                $appointment = app(AppointmentBookingService::class)->create([
                    ...$data,
                    // The record is the authority: the prefilled selects are
                    // convenience, never the source of the booking target.
                    ...self::contextIds($record),
                ]);

                // The pet page shows the appointments right below the
                // header: the relation manager is a separate Livewire
                // component and stays stale unless told to refresh.
                $livewire->dispatch('appointment-created');

                Notification::make()
                    ->success()
                    ->title('Appuntamento prenotato')
                    ->body($appointment->start_time->format('d/m/Y H:i').' — '.$appointment->pet?->name)
                    ->send();
            });
    }

    /**
     * The booking target as form state: the customer's own id, or the pet
     * with its derived owner.
     *
     * @return array<string, mixed>
     */
    private static function contextIds(?Model $record): array
    {
        if ($record instanceof Pet) {
            return [
                'customer_id' => $record->customer_id,
                'pet_id' => $record->getKey(),
            ];
        }

        return [
            'customer_id' => $record?->getKey(),
        ];
    }
}
