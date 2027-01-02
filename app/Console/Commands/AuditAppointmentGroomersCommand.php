<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Appointment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:audit-appointment-groomers')]
#[Description('List appointments whose groomer is not a member of their tenant')]
class AuditAppointmentGroomersCommand extends Command
{
    public function handle(): int
    {
        // La guard #237 difende i NEW write; i riferimenti storici (pre-fix)
        // e gli orfani da detach della membership restano nel DB — il render
        // della relazione user() è oggi assente (leak latente, #338). Audit
        // read-only: il remedio (nullare o riassegnare) resta manuale. L'exit
        // non-zero è healthcheck-friendly per job schedulati, ma il command
        // NON è cablato nel healthcheck del compose: i dati storici pre-#237
        // manterrebbero il check rosso finché non ripuliti a mano — e il
        // check-production-config governa config, non dati (#338).
        $orphans = Appointment::query()
            ->whereNotNull('user_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('tenant_user')
                    ->whereColumn('tenant_user.user_id', 'appointments.user_id')
                    ->whereColumn('tenant_user.tenant_id', 'appointments.tenant_id');
            })
            ->get(['id', 'tenant_id', 'user_id']);

        if ($orphans->isEmpty()) {
            $this->info('No appointment references a groomer outside its tenant.');

            return self::SUCCESS;
        }

        $this->table(
            ['Appointment', 'Tenant', 'user_id'],
            $orphans->map(fn (Appointment $appointment): array => [
                $appointment->id,
                $appointment->tenant_id,
                $appointment->user_id,
            ])->all(),
        );

        $this->error(sprintf(
            '%d appointment(s) reference a groomer that is not a member of their tenant. Null user_id or reassign to a tenant member.',
            $orphans->count(),
        ));

        return self::FAILURE;
    }
}
