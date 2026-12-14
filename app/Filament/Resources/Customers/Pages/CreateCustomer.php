<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\Pets\Schemas\PetForm;
use App\Models\Pet;
use App\Models\Tenant;
use App\Services\AppointmentBookingService;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\HasWizard;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Peniti\FilamentMapbox\Geocoder\AddressInfo;

/**
 * The first-visit wizard (roadmap M4, #240): customer, pet and the first
 * appointment on one screen and in one save. Every step is skippable —
 * "solo anagrafica" stays a first-class outcome — and the booking goes
 * through the same AppointmentBookingService the calendar and the customer
 * context actions use, so the pivot, the pricing and the pair guard are
 * identical everywhere.
 */
class CreateCustomer extends CreateRecord
{
    use HasWizard;

    /**
     * The wizard state keys that belong to the pet and booking steps:
     * everything the customer creation must ignore (the wizard state is
     * flat across all three steps).
     *
     * @var array<int, string>
     */
    private const WIZARD_ONLY_KEYS = [
        'name',
        'species',
        'breed',
        'sex',
        'date_of_birth',
        'size',
        'coat',
        'behavioral_notes',
        'health_notes',
        'start_time',
        'end_time',
        'services',
        'user_id',
        'internal_notes',
    ];

    // The wizard save is one write: customer, pet and appointment must
    // commit together. The panel keeps transactions off by default, so the
    // page opts in — the vendor wraps the whole create() in BEGIN/COMMIT
    // and the service's own transaction becomes a savepoint inside it.
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = CustomerResource::class;

    public function afterCreate(): void
    {
        $state = $this->data;

        // Customer, pet and appointment are one save: a failure halfway
        // must not leave a petless booking or an ownerless pet behind. The
        // booking service opens its own transaction — nested transactions
        // become savepoints, so the whole wizard save is atomic.
        DB::transaction(function () use ($state): void {
            $pet = $this->createWizardPet($state);

            if ($pet === null || blank($state['services'] ?? null)) {
                return;
            }

            app(AppointmentBookingService::class)->create([
                'customer_id' => $this->record->getKey(),
                'pet_id' => $pet->getKey(),
                'start_time' => $state['start_time'] ?? now(),
                'services' => $state['services'],
                'user_id' => $state['user_id'] ?? null,
                'internal_notes' => $state['internal_notes'] ?? null,
            ]);
        });
    }

    public function getSteps(): array
    {
        $customer = CustomerForm::essentialComponents();

        // Skippable wizard: the schema validates every step at submission
        // (the vendor does not exclude skipped steps), so the pet fields
        // are only required when the operator actually started describing
        // a pet — the name is the intent marker. Selecting services on the
        // booking step is the animal's intent marker too: both halves of a
        // booking must be describable, or the submission is rejected, so
        // booking input can never be silently dropped with the pet missing.
        $pet = PetForm::essentialComponents();

        // The name is the intent marker: empty name = the step was
        // skipped, so it must not block the submission of an
        // anagraphic-only save.
        $pet['name']->required(fn (Get $get): bool => filled($get('services')));
        $pet['species']->required(fn (Get $get): bool => filled($get('name')) || filled($get('services')));
        $pet['size']->required(fn (Get $get): bool => filled($get('name')) || filled($get('services')));

        // The end time is computed by the booking service from the
        // services: in the wizard it is display-only (the manual end of a
        // serviceless booking remains a calendar operation), so it is
        // neither required nor dehydrated.
        $booking = AppointmentForm::bookingComponents();

        $endTime = $booking['end_time'];
        assert($endTime instanceof DateTimePicker);
        $endTime->required(false)->dehydrated(false)->validatedWhenNotDehydrated(false);

        return [
            Step::make('Cliente')
                ->icon(Heroicon::OutlinedUserCircle)
                ->schema([
                    $customer['first_name'],
                    $customer['last_name'],
                    $customer['email'],

                    CustomerForm::phoneGroup($customer['phone_country'], $customer['phone']),

                    $customer['address'],
                    $customer['notes'],
                ]),

            Step::make('Animale')
                ->icon(Heroicon::OutlinedHeart)
                ->schema([
                    ...array_values($pet),
                    PetForm::coatComponent(),
                ]),

            Step::make('Prenotazione')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    ...array_values($booking),
                ]),
        ];
    }

    protected function getRedirectUrl(): string
    {
        // The calendar is the dashboard: the natural landing after a
        // first-visit booking. The tenant must be pinned explicitly — the
        // no-argument panel URL falls back to the user's default tenant,
        // which is not necessarily the one the wizard just saved into.
        return Filament::getCurrentPanel()->getUrl(Filament::getTenant());
    }

    protected function hasSkippableSteps(): bool
    {
        return true;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        foreach (self::WIZARD_ONLY_KEYS as $wizardKey) {
            unset($data[$wizardKey]);
        }

        if (! empty($data['address'])) {
            $data['address'] = (string) new AddressInfo(...$data['address']);
        }

        return $data;
    }

    /**
     * The pet described by the wizard's pet step, null when the operator
     * skipped the step (the name is the intent marker). Tenancy is
     * assigned outside of the fillable attributes on purpose: mass
     * assignment must never control it.
     *
     * @param  array<string, mixed>  $state
     */
    private function createWizardPet(array $state): ?Pet
    {
        if (blank($state['name'] ?? null)) {
            return null;
        }

        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            // Fail closed like the inline creation surfaces: the panel
            // always provides a tenant, so this is a misconfigured caller.
            // The rollback flag is explicit because the vendor's catch of
            // a bare Halt COMMITS the pending transaction — the customer
            // INSERT is already inside the page transaction and must not
            // survive a save the wizard declares failed.
            Notification::make()
                ->title('Impossibile completare la creazione')
                ->danger()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        $pet = new Pet(collect($state)->only([
            'name',
            'species',
            'sex',
            'size',
            'coat',
        ])->all());
        $pet->customer_id = $this->record->getKey();
        $pet->tenant_id = $tenant->id;
        $pet->save();

        return $pet;
    }
}
