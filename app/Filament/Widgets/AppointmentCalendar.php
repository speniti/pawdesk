<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Customers\Actions\FirstVisitWizard;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Tenant;
use App\Services\AppointmentBookingService;
use App\Support\PeriodBound;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Peniti\FilamentCalendar\Calendar\Event;
use Peniti\FilamentCalendar\Widgets\Calendar;
use Spatie\OpeningHours\OpeningHours;

class AppointmentCalendar extends Calendar
{
    public array $options = [
        'aspectRatio' => '16/10',
        'headerToolbar' => [
            'left' => 'timeGridDay,timeGridWeek,dayGridMonth',
            'center' => 'title',
            // FullCalendar: la virgola compatta i bottoni in un chunk a
            // bordi condivisi, lo spazio li separa in gruppi con gap e
            // angoli propri — [navigazione+Oggi] | [Nuovo cliente]. I token
            // effettivi nascono dai gate in parseOptions(): mai un token
            // senza il bottone corrispondente (chip morta nel vendor).
            // "Aggiorna" rimosso in #265 (il resync esterno è del poll a
            // metodo) e "Richieste" in #267 (la coda vive come voce di
            // navigazione con badge nativo).
            'right' => 'prev,next,today newCustomer',
        ],
        'initialView' => 'timeGridWeek',
    ];

    protected static string $resource = AppointmentResource::class;

    protected static ?int $sort = 10;

    /**
     * Override fail-closed dell'edit() del plugin (#328): il vendor parsa le
     * stringhe client con Carbon::parse nudo (garbage → InvalidFormatException
     * → 500) e su end assente scrive end_time null sulla colonna NOT NULL
     * (QueryException). Qui un range non interpretabile skippa l'update
     * (nessun cambiamento, nessuna notifica di successo, ma il calendario si
     * risincronizza per far tornare la optimistic UI alla server-truth) e un
     * end assente conserva l'end_time esistente — il drag sposta solo
     * l'inizio. Nota: end='' (che il vendor trattava come assente via
     * empty()) qui è garbage → skip: più conservativo, nessun flusso
     * legittimo lo invia. Il ramo end-null è raggiungibile solo da request
     * craftata: lo slot all-day è disabilitato (ruling #328-2, getAllDaySlot
     * → false), il client legittimo manda sempre un end.
     */
    public function edit(int|string $id, string $start, ?string $end, bool $allDay): void
    {
        $rangeStart = PeriodBound::parse($start);

        if ($rangeStart === null) {
            $this->refreshEvents();

            return;
        }

        $rangeEnd = null;

        if ($end !== null) {
            $rangeEnd = PeriodBound::parse($end);

            if ($rangeEnd === null) {
                $this->refreshEvents();

                return;
            }
        }

        $this->updateRecord(
            $this->resolveRecord($id),
            $rangeStart->setTimezone(config('app.timezone')),
            $rangeEnd?->setTimezone(config('app.timezone')),
            $allDay,
        );

        $this->refreshEvents();
        $this->success();
    }

    public function fetchEvents(string $start, string $end): array
    {
        // Il JS legittimo manda ISO 8601: un range non interpretabile
        // (request craftata o client rotto) degrada a lista vuota esplicita,
        // mai una 500 o un bound fantasma "oggi" (#325). Il parse fail-closed
        // è PeriodBound, la stessa fonte dei filtri (#263).
        $rangeStart = PeriodBound::parse($start);
        $rangeEnd = PeriodBound::parse($end);

        if ($rangeStart === null || $rangeEnd === null) {
            return [];
        }

        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();

        $appointments = Appointment::query()
            ->where('tenant_id', $tenant->id)
            ->whereBetween('start_time', [$rangeStart, $rangeEnd])
            ->with(['customer', 'pet', 'services'])
            ->get();

        return $appointments->map(fn (Appointment $appointment) => new Event(
            id: (string) $appointment->id,
            title: $appointment->pet->name.' - '.$appointment->customer->fullName,
            start: $appointment->start_time,
            end: $appointment->end_time,
            backgroundColor: $this->getStatusColor($appointment->status),
            editable: $this->isEditable($appointment->status),
            startEditable: $this->isEditable($appointment->status),
        ))->all();
    }

    /**
     * Ruling #328-2: gli appuntamenti del salone non hanno un concetto
     * all-day — lo slot viene spento così il client legittimo non può mai
     * raggiungere il ramo end-null dell'edit() (che resta fail-closed per le
     * request craftate).
     */
    public function getAllDaySlot(): bool
    {
        return false;
    }

    public function getBusinessHours(): ?OpeningHours
    {
        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();

        $spatieHours = collect($tenant->opening_hours)
            ->filter()
            ->mapWithKeys(fn (array $ranges, string $day): array => [
                $day => collect($ranges)
                    ->map(fn (array $range): string => $range['open'].'-'.$range['close'])
                    ->all(),
            ]);

        if ($spatieHours->isEmpty()) {
            return null;
        }

        /** @var array{
         *  monday?: array<array|string>, tuesday?: array<array|string>,
         *  wednesday?: array<array|string>, thursday?: array<array|string>,
         *  friday?: array<array|string>, saturday?: array<array|string>,
         *  sunday?: array<array|string>, exceptions?: array<array<array|string>>
         * } $hours
         */
        $hours = $spatieHours->all();

        return OpeningHours::create($hours);
    }

    public function getSlotDuration(): string
    {
        $minutes = $this->getSlotDurationMinutes();

        return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
    }

    protected function calendarActions(): array
    {
        return [
            CreateAction::make()
                ->slideOver()
                ->modalWidth(Width::ExtraLarge)
                ->mountUsing(fn (array $arguments, Schema $schema) => $schema->fill([
                    'start_time' => $arguments['start'] ?? null,
                    'end_time' => $arguments['end'] ?? null,
                ])),

            DeleteAction::make(),

            EditAction::make()
                ->slideOver()
                ->modalWidth(Width::ExtraLarge)
                ->using(function (array $data, Model $record) {
                    // A missing key must stay conservative (no sync), while an
                    // empty list is the operator emptying the appointment and
                    // must detach every service.
                    $serviceIds = $data['services'] ?? null;
                    unset($data['services']);

                    // Defense in depth for the form validation: the status
                    // may only change along a legal state machine transition,
                    // no matter how the submitted data was produced.
                    if ($record instanceof Appointment) {
                        $this->assertLegalStatusTransition($record, $data['status'] ?? null);
                    }

                    /** @var Tenant $tenant */
                    $tenant = Filament::getTenant();

                    $pet = isset($data['pet_id'])
                        ? Pet::where('tenant_id', $tenant->id)->find($data['pet_id'])
                        : ($record instanceof Appointment ? $record->pet : null);

                    // #339: mirror the pet lookup at the write boundary for
                    // the groomer — the edit bypasses the booking service,
                    // so the schema rule is its only other gate. A submitted
                    // user_id that is not a member of the booted tenant
                    // (crafted request bypassing the schema validation)
                    // degrades to the existing groomer instead of
                    // persisting a cross-tenant reference.
                    if (isset($data['user_id'])) {
                        $groomerExists = $tenant->users()
                            ->whereKey($data['user_id'])
                            ->exists();

                        if (! $groomerExists) {
                            unset($data['user_id']);
                        }
                    }

                    $booking = app(AppointmentBookingService::class);

                    if (! empty($serviceIds) && isset($data['start_time'])) {
                        $data['end_time'] = $booking->calculateEndTime($data['start_time'], $serviceIds, $pet);
                    }

                    // Services are synced before the update so that, when the same
                    // edit completes the appointment, the generated treatment totals
                    // reflect the new pivot. One transaction keeps them atomic.
                    DB::transaction(function () use ($data, $record, $serviceIds, $pet, $tenant, $booking): void {
                        if ($record instanceof Appointment) {
                            // The pre-flight check read the in-memory status:
                            // re-verify on a row lock, so a concurrent request
                            // cannot slip an illegal transition between the
                            // check and the write.
                            $locked = Appointment::query()
                                ->where('tenant_id', $tenant->id)
                                ->whereKey($record->getKey())
                                ->lockForUpdate()
                                ->first();

                            if ($locked === null) {
                                throw new Halt;
                            }

                            $this->assertLegalStatusTransition($locked, $data['status'] ?? null);
                        }

                        if (is_array($serviceIds) && $record instanceof Appointment) {
                            $booking->syncServicesWithPivotData($record, $serviceIds, $pet);
                        }

                        $record->update($data);
                    });
                })
                ->extraModalFooterActions(function () {
                    $deleteAction = Arr::get($this->cachedActions, 'delete');

                    return array_filter([
                        $deleteAction?->extraAttributes(['class' => 'ml-auto order-last']),
                        ...$this->getTransitionActions(),
                    ]);
                }),

            ViewAction::make()
                ->slideOver()
                ->modalWidth(Width::ExtraLarge)
                ->extraModalFooterActions(function () {
                    $editAction = Arr::get($this->cachedActions, 'edit');

                    return array_filter([
                        $editAction,
                        ...$this->getTransitionActions(),
                    ]);
                }),
        ];
    }

    protected function customCalendarActions(): array
    {
        // The plugin renders a FullCalendar custom button for every action
        // in this list without evaluating visible() or authorize() (vendor
        // Calendar::customButtons()), so the authorization filter happens
        // here: operators without a capability get no toolbar button and
        // no mountable action at all. The array order IS the toolbar order
        // (the tokens in parseOptions derive from these names).
        $actions = [];

        // The first-visit wizard took the place of "Nuovo appuntamento" in
        // the toolbar (rework ruling on #240, 14/12/2026, superseding the
        // M1.3 ruling): the task a new client actually starts on the phone
        // gets the first-class entry point, while booking for an existing
        // client stays on the slot gesture — which is also the better tool
        // for it, since the operator picks the exact slot they see. The
        // gate is the customer policy: the wizard's root capability is
        // creating the customer.
        if (CustomerResource::canCreate()) {
            $actions[] = FirstVisitWizard::make();
        }

        return $actions;
    }

    /**
     * The vendor mount() is final and runs this hook to finalize the
     * calendar options. The task tokens are DERIVED from the mounted
     * actions (FullCalendar names custom buttons after them): a single
     * source of truth, so a token can never exist without its button —
     * which would render as an empty inert button shell. The static
     * default in $options never reaches FullCalendar: this rebuild wins.
     */
    protected function parseOptions(array $options): array
    {
        $taskTokens = collect($this->customCalendarActions())
            ->map(fn (Action $action): string => $action->getName())
            ->all();

        $options['headerToolbar']['right'] = $taskTokens === []
            ? 'prev,next,today'
            : 'prev,next,today '.implode(' ', $taskTokens);

        return parent::parseOptions($options);
    }

    // The $model parameter is not used — the service always saves
    // appointments — but the signature is dictated by the plugin trait
    // (vendor InteractsWithCalendarActions::save) and must not be narrowed.
    protected function save(array $data, string $model): Model|false
    {
        // #221: the vendor CreateAction freezes authorize(canCreate()) into
        // the action configuration, so the mount/call-time checks reuse that
        // single bool — if a vendor refactor (or a local override of
        // configureCreateAction) ever drops it, the Livewire mount stays
        // client-invocable and this is the last gate before the write. Every
        // CreateAction path (slot click included) funnels through here, so
        // the policy check lives at the write boundary, not on the wrappers;
        // the first-visit wizard books through the service directly and is
        // gated by the customer policy (ruling #240).
        if (! AppointmentResource::canCreate()) {
            Notification::make()
                ->title('Creazione non consentita')
                ->body('Non hai i permessi per creare un appuntamento.')
                ->danger()
                ->send();

            throw new Halt;
        }

        // The booking logic lives in the shared service (#232): the calendar
        // create, the customer-context actions and the first-visit wizard
        // all go through the same transaction. This calendar only ever
        // saves appointments.
        return app(AppointmentBookingService::class)->create($data);
    }

    protected function updateRecord(?Model $record, Carbon $start, ?Carbon $end, bool $allDay): void
    {
        // Records already resolve through the tenant-scoped query, but this
        // path has no policy check of its own: keep the guard explicit so a
        // foreign record can never be moved, even if resolution ever changes.
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null || ! $record instanceof Appointment || $record->tenant_id !== $tenant->id) {
            return;
        }

        // #329: i flag editable/startEditable degli Event sono solo client
        // — il guard server-side applica lo stesso contratto alla request
        // craftata: la timeline di un Completed/Cancelled/NoShow è storico
        // e non si sposta (il path modale è coperto dalla transition rule,
        // il drag non cambia status ma sposta la timeline).
        if (! $this->isEditable($record->status)) {
            return;
        }

        $record->update([
            'start_time' => $start,
            // Ruling #328: un drag senza end conserva l'ISTANTE dell'end
            // esistente invece di scrivere null sulla colonna NOT NULL —
            // il drag sposta solo l'inizio (la durata cambia). Ramo
            // raggiungibile solo da request craftata: lo slot all-day è
            // disabilitato (ruling #328-2).
            'end_time' => $end ?? $record->end_time,
        ]);
    }

    /**
     * Stop the save path before any write when the submitted status is not
     * legal for the record's current status. Mirrors the form validation,
     * which rejects the same change earlier with an inline field error.
     */
    private function assertLegalStatusTransition(Appointment $record, mixed $status): void
    {
        $target = AppointmentStatus::tryFromState($status);

        if ($target === null || AppointmentStatus::allows($record->status, $target)) {
            return;
        }

        Notification::make()
            ->title('Transizione non consentita')
            ->body("Lo stato dell'appuntamento non può passare da {$record->status->getLabel()} a {$target->getLabel()}.")
            ->danger()
            ->send();

        throw new Halt;
    }

    private function getSlotDurationMinutes(): int
    {
        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();

        // A misconfigured zero or negative slot would crash the rounding
        // arithmetic below and the calendar grid anyway: clamp to one minute
        // so the button degrades instead of erroring.
        return max(1, (int) data_get($tenant->settings, 'slot_duration_minutes', 30));
    }

    private function getStatusColor(AppointmentStatus $status): string
    {
        $colorName = $status->getColor();
        $palette = FilamentColor::getColor($colorName);

        return $palette[500] ?? $palette[600] ?? '#6b7280';
    }

    /**
     * @return array<int, Action>
     */
    private function getTransitionActions(): array
    {
        $record = $this->getRecord();
        if (! $record instanceof Appointment) {
            return [];
        }

        /** @var Appointment $record */
        $status = $record->status;
        $actions = [];

        foreach ($status->nextStatuses() as $nextStatus) {
            $actions[] = Action::make($nextStatus->value)
                ->label($nextStatus->getLabel())
                ->color($nextStatus->getColor())
                ->requiresConfirmation()
                ->modalHeading("Cambia stato in {$nextStatus->getLabel()}")
                ->modalDescription("Sei sicuro di voler cambiare lo stato dell'appuntamento in {$nextStatus->getLabel()}?")
                ->action(fn () => $this->transitionStatus($record, $nextStatus));
        }

        return $actions;
    }

    private function isEditable(AppointmentStatus $status): bool
    {
        return ! in_array($status, [AppointmentStatus::Completed, AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true);
    }

    private function transitionStatus(Appointment $record, AppointmentStatus $nextStatus): void
    {
        // Transition actions bypass the resource policies, so keep the same
        // explicit tenant guard as the drag-and-drop path: a foreign record
        // can never be transitioned, even if its resolution ever changes.
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null || $record->tenant_id !== $tenant->id) {
            return;
        }

        if (! $record->status->canTransitionTo($nextStatus)) {
            return;
        }

        DB::transaction(function () use ($record, $nextStatus, $tenant): void {
            // Same TOCTOU guard as the edit path: re-verify on a row lock,
            // since the in-memory status may be stale by now.
            $locked = Appointment::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null || ! $locked->status->canTransitionTo($nextStatus)) {
                return;
            }

            $locked->update(['status' => $nextStatus]);
        });
        $this->refreshEvents();
    }
}
