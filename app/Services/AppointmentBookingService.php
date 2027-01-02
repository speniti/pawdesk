<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The booking logic every appointment-creating surface shares: the
 * calendar widget (#232), the "Prenota" actions in the customer context,
 * and the first-visit wizard action on the calendar toolbar (#240). One
 * transaction keeps the create, the services pivot and the treatment
 * totals atomic (#80).
 */
class AppointmentBookingService
{
    /**
     * @param  array<int, int|string>  $serviceIds
     */
    public function calculateEndTime(string $startTime, array $serviceIds, ?Pet $pet): Carbon
    {
        $tenant = $this->tenant();

        $services = Service::where('tenant_id', $tenant->id)
            ->whereIn('id', $serviceIds)
            ->get();
        $totalMinutes = AppointmentPriceCalculator::totalDuration($services, $pet);

        return Carbon::parse($startTime)->addMinutes($totalMinutes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Appointment
    {
        $serviceIds = $data['services'] ?? [];
        unset($data['services']);

        $tenant = $this->tenant();

        // The pet must belong to the customer the appointment is booked
        // for. The form's option filters only constrain what the UI can
        // select: this lookup is the write boundary, so a pet of another
        // customer (same tenant) or of another tenant is rejected here.
        // Mirrors the widget's status-transition guard: notify, then halt
        // before any write.
        $pet = null;

        if (isset($data['pet_id'])) {
            $pet = Pet::query()
                ->where('tenant_id', $tenant->id)
                ->where('customer_id', $data['customer_id'])
                ->find($data['pet_id']);

            if ($pet === null) {
                Notification::make()
                    ->title('Animale non valido')
                    ->body("L'animale selezionato non appartiene al cliente dell'appuntamento.")
                    ->danger()
                    ->send();

                throw new Halt;
            }
        }

        // The groomer must belong to the booted tenant: the select's options
        // are filtered in the UI, but the state is not validated at this
        // write boundary — a forged
        // user_id of another tenant passes the FK (users.id has no tenant
        // compositing) and persists a cross-tenant reference rendered from
        // the relationship to the operators (#237). Mirrors the pet guard
        // above: notify, then halt before any write. null stays allowed:
        // the groomer is optional.
        if (isset($data['user_id'])) {
            $groomerExists = $tenant->users()
                ->whereKey($data['user_id'])
                ->exists();

            if (! $groomerExists) {
                Notification::make()
                    ->title('Toelettatore non valido')
                    ->body('Il toelettatore selezionato non appartiene a questo salone.')
                    ->danger()
                    ->send();

                throw new Halt;
            }
        }

        if (! empty($serviceIds) && isset($data['start_time'])) {
            $data['end_time'] = $this->calculateEndTime($data['start_time'], $serviceIds, $pet);
        }

        // Tenancy is never operator input: it is assigned here, outside the
        // form data, like every other creation in the panel.
        $data['tenant_id'] = $tenant->id;

        // Create and pivot sync share one transaction (#80): the create can
        // already fire treatment generation through the observer, and a
        // failed sync must not leave a serviceless appointment behind.
        return DB::transaction(function () use ($data, $serviceIds, $pet): Appointment {
            $appointment = new Appointment($data);
            $appointment->save();

            if ($serviceIds) {
                $this->syncServicesWithPivotData($appointment, $serviceIds, $pet);

                // If the create landed directly on Completed — the form's
                // state machine blocks it, but create() does not — the
                // observer generated the treatment against the empty pivot,
                // so its totals are zero. The pivot is authoritative now:
                // refresh within the same transaction (#80).
                if ($appointment->status === AppointmentStatus::Completed) {
                    app(TreatmentService::class)->refreshTotals($appointment);
                }
            }

            return $appointment;
        });
    }

    /**
     * @param  array<int, int|string>  $serviceIds
     */
    public function syncServicesWithPivotData(Appointment $appointment, array $serviceIds, ?Pet $pet = null): void
    {
        $tenant = $this->tenant();

        $services = Service::where('tenant_id', $tenant->id)
            ->whereIn('id', $serviceIds)
            ->get();
        $pet ??= $appointment->pet;

        $pivotData = AppointmentPriceCalculator::buildPivotData($services, $pet);
        $appointment->services()->sync($pivotData);

        // sync() writes rows without touching the relation cache: drop the
        // possibly-loaded (and now stale, e.g. empty when the created observer
        // read it before the sync) collection so later reads re-query. (#80)
        $appointment->unsetRelation('services');
    }

    /**
     * Every booking surface runs inside the tenant panel: reaching a null
     * tenant means a misconfigured caller, never a data problem — so it
     * fails closed instead of guessing.
     *
     * @throws RuntimeException without a tenant in context
     */
    private function tenant(): Tenant
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        return $tenant ?? throw new RuntimeException('Nessun tenant attivo: impossibile prenotare.');
    }
}
