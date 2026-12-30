<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\Treatment;
use App\Support\DeletionImpact;

/**
 * L'avviso informativo della #306 (ruling: niente blocco — la delete di un
 * cliente con dati personali tocca il diritto all'oblio GDPR; l'operatore
 * deve però vedere COSA distrugge prima di confermare). Le FK del dominio
 * sono tutte cascadeOnDelete: la descrizione elenca i conteggi reali.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
});

function customerWithHistory(Tenant $tenant, int $petsCount = 2, int $perPetAppointments = 1, int $treatmentsPerAppointment = 1): Customer
{
    $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);

    foreach (range(1, $petsCount) as $index) {
        $pet = Pet::factory()->create([
            'customer_id' => $customer->id,
            'tenant_id' => $tenant->id,
            'name' => "Pet{$index}",
        ]);

        foreach (range(1, $perPetAppointments) as $appointmentIndex) {
            $appointment = Appointment::factory()->forTenant($tenant)->create([
                'customer_id' => $customer->id,
                'pet_id' => $pet->id,
            ]);

            foreach (range(1, $treatmentsPerAppointment) as $treatmentIndex) {
                Treatment::factory()->forAppointment($appointment)->create([
                    'customer_id' => $customer->id,
                    'pet_id' => $pet->id,
                ]);
            }
        }
    }

    return $customer;
}

test('il messaggio per un cliente elenca animali appuntamenti e trattamenti con la pluralizzazione italiana', function () {
    $customer = customerWithHistory($this->tenant, petsCount: 2, perPetAppointments: 1, treatmentsPerAppointment: 1);

    expect(DeletionImpact::customerMessage($customer))
        ->toContain('Eliminando «')
        ->toContain($customer->fullName)
        ->toContain('2 animali')
        ->toContain('2 appuntamenti')
        ->toContain('2 trattamenti')
        ->toContain('irreversibile');
});

test('il messaggio usa il singolare italiano con un solo elemento collegato', function () {
    $customer = customerWithHistory($this->tenant, petsCount: 1, perPetAppointments: 1, treatmentsPerAppointment: 1);

    expect(DeletionImpact::customerMessage($customer))
        ->toContain('1 animale')
        ->toContain('1 appuntamento')
        ->toContain('1 trattamento')
        ->not->toContain('1 animali')
        ->not->toContain('1 appuntamenti');
});

test('un record nudo non produce messaggio e lascia la conferma default del vendor', function () {
    // Il pet nudo va su un customer separato: se fosse figlio del customer
    // nudo, quest'ultimo avrebbe 1 animale e non sarebbe più «nudo».
    $nakedCustomer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $nakedPet = Pet::factory()->create([
        'customer_id' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id,
        'tenant_id' => $this->tenant->id,
    ]);

    expect(DeletionImpact::customerMessage($nakedCustomer))->toBeNull()
        ->and(DeletionImpact::petMessage($nakedPet))->toBeNull();
});

test('il messaggio per un pet elenca appuntamenti e trattamenti ma non gli animali', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->forTenant($this->tenant)->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    Treatment::factory()->forAppointment($appointment)->create([
        'customer_id' => $customer->id,
        'pet_id' => $pet->id,
    ]);

    expect(DeletionImpact::petMessage($pet))
        ->toContain('Eliminando «')
        ->toContain($pet->name)
        ->toContain('1 appuntamento')
        ->toContain('1 trattamento')
        ->not->toContain('animale');
});

test('il messaggio bulk dei clienti annuncia quanti hanno storico collegato', function () {
    $withHistory = customerWithHistory($this->tenant);
    $naked = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    $message = DeletionImpact::customerBulkMessage(collect([$withHistory, $naked]));

    expect($message)
        ->toContain('1 cliente selezionato')
        ->toContain('storico')
        ->not->toContain('2 clienti');
});

test('il messaggio bulk con tutti clienti con storico usa la pluralizzazione', function () {
    $first = customerWithHistory($this->tenant);
    $second = customerWithHistory($this->tenant);

    expect(DeletionImpact::customerBulkMessage(collect([$first, $second])))
        ->toContain('2 clienti selezionati');
});

test('il messaggio bulk dei pet annuncia quanti hanno storico collegato', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $withHistory = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);
    $naked = Pet::factory()->create(['customer_id' => $customer->id, 'tenant_id' => $this->tenant->id]);

    $appointment = Appointment::factory()->forTenant($this->tenant)->create([
        'customer_id' => $customer->id,
        'pet_id' => $withHistory->id,
    ]);

    expect(DeletionImpact::petBulkMessage(collect([$withHistory, $naked])))
        ->toContain('1 animale selezionato')
        ->toContain('storico');
});

test('il messaggio bulk senza storico collegato è null', function () {
    // Fixture separate: il pet senza storico su un customer che resta nudo,
    // così entrambi i messaggi bulk devono essere null contemporaneamente.
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $naked = Pet::factory()->create([
        'customer_id' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id,
        'tenant_id' => $this->tenant->id,
    ]);

    expect(DeletionImpact::customerBulkMessage(collect([$customer])))->toBeNull()
        ->and(DeletionImpact::petBulkMessage(collect([$naked])))->toBeNull();
});
