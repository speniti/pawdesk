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
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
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
 *
 * Gate note: #332 — the authorize is pinned to the appointment policy via
 * a closure. The plain form authorize('create', Appointment::class) gets
 * resolved by the vendor with the page's (or table row's) record PREPENDED
 * to the Gate arguments (CanBeAuthorized::parseAuthorizationArguments), so
 * the pet page would check PetPolicy::create and the customer pages plus
 * table rows CustomerPolicy::create: the three predicates are identical
 * today
 * (staff + tenant membership) but the link was only implicit. The closure
 * bypasses the record prepend and gates every surface on the same ability
 * that creates the appointment.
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
            // #332: the closure pins the APPOINTMENT policy on every
            // surface — the plain form would resolve the page/row record's
            // policy (see the Gate note above).
            ->authorize(fn (): bool => Gate::allows('create', Appointment::class))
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

                $configured = AppointmentForm::configure($schema);

                // The booking is bound to the record, so the identifying
                // selects are locked here — in the schema closure, not in
                // mountUsing: the closure re-evaluates on every Livewire
                // request while the modal is open (live() updates,
                // validation errors, submit), whereas mountUsing runs once
                // at mount and its mutations would vanish from the second
                // request on. withHidden: true because the pet select is
                // invisible until the customer state is filled, and an
                // invisible component is not reachable otherwise. Disabled
                // fields are not dehydrated (vendor CanBeDisabled sets
                // saved(false)), so this state never reaches the service:
                // the context ids forced in the action below are the only
                // source — and the service guard rejects any pair the
                // record itself cannot own.
                $configured->getComponentByStatePath('customer_id', withHidden: true)?->disabled();

                if ($record instanceof Pet) {
                    $configured->getComponentByStatePath('pet_id', withHidden: true)?->disabled();
                }

                return $configured;
            })
            // An explicit fill skips the field defaults (vendor fill():
            // defaults only hydrate a null fill), so the start is filled
            // here with the same minute precision the calendar uses.
            ->mountUsing(function (Schema $schema, ?Model $record): void {
                $schema->fill([
                    ...self::contextIds($record),
                    'start_time' => Carbon::now()->format('Y-m-d H:i'),
                ]);
            })
            ->action(function (array $data, ?Model $record, Component $livewire): void {
                // #335: the action-level authorize (#332) is the first gate
                // (render, mount, call); this is the LAST one before the
                // write — the same belt-and-braces as
                // AppointmentCalendar::save() (#221): if a vendor refactor
                // ever drops the upstream checks, the Livewire mount stays
                // client-invocable and a request that reaches the service
                // with the permission revoked still gets denied here.
                if (! Gate::allows('create', Appointment::class)) {
                    Notification::make()
                        ->title('Creazione non consentita')
                        ->body('Non hai i permessi per creare un appuntamento.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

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
     *
     * @throws InvalidArgumentException for a record that is neither a
     *                                  customer nor a pet (#336): today
     *                                  unreachable (visible() gates the
     *                                  action and the registered surfaces
     *                                  pass structurally fixed types), but
     *                                  the #332 pin makes the authorize
     *                                  record-independent — a future
     *                                  surface registering this action
     *                                  with a foreign record must not
     *                                  silently write its key into
     *                                  customer_id.
     */
    private static function contextIds(?Model $record): array
    {
        if ($record instanceof Pet) {
            return [
                'customer_id' => $record->customer_id,
                'pet_id' => $record->getKey(),
            ];
        }

        if ($record instanceof Customer) {
            return [
                'customer_id' => $record->getKey(),
            ];
        }

        throw new InvalidArgumentException('Il record dell\'azione Prenota deve essere un cliente o un animale.');
    }
}
