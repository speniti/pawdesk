<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Service;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Delete guard for services with appointment history (#244): the
 * `appointment_service` pivot is cascadeOnDelete on service_id, so deleting
 * a service silently destroys the applied_price / duration_minutes snapshot
 * of every past appointment. Same discipline as UsersTable::removeUser():
 * the decision happens inside the transaction that deletes, on a locked
 * row, so the check and the write cannot interleave with a booking landing
 * in between from the same connection. A booking committed in between from
 * another connection is caught by the RESTRICT constraint and explained via
 * raceMessage() (#303). The caller decides how to communicate the refusal —
 * a danger notification on the record action, reportBulkProcessingFailure()
 * on the bulk — because those flows report failure differently.
 *
 * The history check bypasses global scopes (tenancy included): the panel
 * scopes tenant-owned models at boot, but the integrity decision must not
 * depend on context — every pivot row referencing the service blocks the
 * delete, whatever wrote it. The service re-fetch keeps the scopes instead,
 * so in the panel a foreign row stays invisible rather than touchable.
 */
final class ServiceDeletionGuard
{
    public static function blockedMessage(int $appointmentCount): string
    {
        return trans_choice(
            'Ha :count appuntamento nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.|Ha :count appuntamenti nello storico: eliminarlo cancellerebbe i prezzi e le durate registrati. Archivialo per toglierlo dalla prenotazione.',
            $appointmentCount,
        );
    }

    /**
     * Deletes the service unless it has appointment history. $onBlocked
     * runs inside the transaction with the count, before any write: the
     * delete is skipped and false is returned. A record that vanished
     * before the call also returns false without notifying (the default
     * Filament behavior for an already-deleted record).
     */
    public static function delete(Service $record, ?Closure $onBlocked = null): bool
    {
        return DB::transaction(function () use ($record, $onBlocked): bool {
            $service = Service::query()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->first();

            if ($service === null) {
                return false;
            }

            $appointmentCount = self::appointmentCount($service);

            if ($appointmentCount > 0) {
                if ($onBlocked !== null) {
                    $onBlocked($appointmentCount);
                }

                return false;
            }

            return (bool) $service->delete();
        });
    }

    public static function hasAppointmentHistory(Service $service): bool
    {
        return self::appointmentCount($service) > 0;
    }

    /**
     * The TOCTOU landing between the count and the delete (#303) cannot be
     * prevented — the guard is a check, the RESTRICT constraint is the
     * enforceable decision — but its failure is explained, not thrown
     * through as the generic Filament error. The record survives via
     * transaction rollback.
     */
    public static function raceMessage(): string
    {
        return 'Il servizio ha preso appuntamenti nel frattempo: l\'eliminazione è stata bloccata a livello database. Ricarica la pagina per riprovare.';
    }

    /**
     * The complete number of appointments referencing the service, global
     * scopes off — see the class docblock.
     */
    private static function appointmentCount(Service $service): int
    {
        return $service->appointments()->withoutGlobalScopes()->count();
    }
}
