<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Schemas;

use App\Enums\AppointmentStatus;
use App\Enums\Coat;
use App\Enums\Size;
use App\Filament\Components\FailClosedDateTimePicker;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\Pets\Schemas\PetForm;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\AppointmentPriceCalculator;
use App\Support\AddressState;
use App\Support\Money;
use App\Support\PeriodBound;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

class AppointmentForm
{
    /**
     * The booking fields shared by the appointment surfaces: the calendar
     * create/edit form composes them into its sections, and the first-visit
     * wizard (#240) puts them on its booking step — where the pet does not
     * exist yet and is described by the wizard's own size and coat state.
     * Every component resolves the pet through resolvePet(), so the coat
     * filtering, the price summary and the duration math are accurate on
     * both surfaces from a single definition.
     *
     * @return array<string, Component>
     */
    public static function bookingComponents(): array
    {
        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();

        return [
            'start_time' => FailClosedDateTimePicker::make('start_time')
                ->label('Inizio')
                ->required()
                ->seconds(false)
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Set $set, Get $get) => self::recalculateEndTime($set, $get))
                ->partiallyRenderComponentsAfterStateUpdated(['end_time'])
                ->default(now()),

            'end_time' => FailClosedDateTimePicker::make('end_time')
                ->label('Fine')
                ->seconds(false)
                ->disabled(fn (Get $get): bool => filled($get('services')))
                ->required(fn (Get $get): bool => blank($get('services')))
                // Manual ends stay operator-owned: only a clearly
                // wrong entry (before the start) is rejected.
                // afterOrEqual, not after: a zero-minute service
                // makes the computed end coincide with the start.
                ->afterOrEqual('start_time')
                // Ruling #328: niente ->saved() — col vendor default un campo
                // disabled non è dehydrated, quindi l'end_time con servizi
                // pieni arriva SOLO dal ricalcolo server-side (booking
                // service in create e using() in edit, copertura della
                // colonna NOT NULL). Il vendor valida i disabled anche
                // non-dehydrated (isValidatedWhenNotDehydrated default true):
                // qui spento, così un valore craftato viene ignorato del
                // tutto invece di bloccare il salvataggio. A servizi vuoti il
                // campo è enabled: resta dehydrated e validato in mano
                // all'operatore.
                ->validatedWhenNotDehydrated(false),

            'services' => Select::make('services')
                ->label('Servizi')
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->afterStateUpdated(fn (Set $set, Get $get) => self::recalculateEndTime($set, $get))
                ->partiallyRenderComponentsAfterStateUpdated(['end_time', 'price_summary'])
                ->options(function (callable $get) use ($tenant): array {
                    $query = Service::where('tenant_id', $tenant->id)
                        ->where('status', 'active');

                    $coat = self::petCoat($get('pet_id')) ?? self::coatFromState($get('coat'));

                    if ($coat !== null) {
                        $query->where(fn ($q) => $q
                            ->whereNull('coat')
                            ->orWhere('coat', $coat->value));
                    }

                    return $query->orderBy('name')->pluck('name', 'id')->all();
                }),

            'price_summary' => TextEntry::make('price_summary')
                ->label('Riepilogo Costi')
                ->state(fn (Get $get): string => self::summarizeServices($get('services') ?? [], self::resolvePet($get)))
                ->live()
                ->columnSpanFull(),

            'user_id' => Select::make('user_id')
                ->label('Toelettatore')
                ->options(fn () => $tenant->users()->pluck('name', 'users.id'))
                ->rule(fn (): Closure => self::groomerRule())
                ->searchable()
                ->nullable()
                ->preload(),

            'internal_notes' => Textarea::make('internal_notes')
                ->label('Note interne')
                ->maxLength(1000)
                ->rows(3)
                ->columnSpanFull(),
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        /** @var Tenant $tenant */
        $tenant = Filament::getTenant();

        // The booking fields (times, services, summary, groomer, notes) are
        // the shared definition the first-visit wizard consumes too (#240):
        // configuring them here keeps the calendar surfaces and the wizard
        // on one source of truth.
        $booking = self::bookingComponents();

        return $schema
            ->components([
                Section::make('Cliente e Animale')
                    ->icon(Heroicon::OutlinedHeart)
                    ->schema([
                        Select::make('customer_id')
                            ->label('Cliente')
                            ->relationship('customer', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Customer $record): string => $record->fullName)
                            ->searchable(['first_name', 'last_name', 'email', 'phone'])
                            ->required()
                            ->live()
                            ->preload()
                            ->createOptionForm(array_values(CustomerForm::essentialComponents()))
                            ->createOptionUsing(fn (array $data): int => self::createCustomer($data)->getKey())
                            ->createOptionAction(fn (Action $action) => $action
                                ->label('Nuovo cliente')
                                ->modalHeading('Nuovo cliente')
                                ->slideOver()
                                ->modalWidth(Width::ExtraLarge)
                                ->authorize('create', Customer::class)),

                        Select::make('pet_id')
                            ->label('Animale')
                            ->options(fn (callable $get) => Pet::where('customer_id', $get('customer_id'))
                                ->where('tenant_id', $tenant->id)
                                ->pluck('name', 'id'))
                            ->searchable()
                            ->required()
                            ->live()
                            ->visible(fn (callable $get): bool => filled($get('customer_id')))
                            ->disabled(fn (callable $get): bool => blank($get('customer_id')))
                            ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                                self::removeIncompatibleServices($set, $get, $state);
                                self::recalculateEndTime($set, $get);
                            })
                            ->partiallyRenderComponentsAfterStateUpdated(['end_time', 'price_summary'])
                            ->saved()
                            // Coat is optional but offered: it unlocks the
                            // coat-specific services and price variations
                            // from the very first visit.
                            ->createOptionForm([...array_values(PetForm::essentialComponents()), PetForm::coatComponent()])
                            ->createOptionUsing(fn (array $data, Get $get): int => self::createPet($data, $get('customer_id'))->getKey())
                            ->createOptionAction(fn (Action $action) => $action
                                ->label('Nuovo pet')
                                ->modalHeading('Nuovo pet')
                                ->slideOver()
                                ->modalWidth(Width::ExtraLarge)
                                ->authorize('create', Pet::class)),

                        $booking['user_id'],
                    ]),

                Section::make('Data e Ora')
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([
                        $booking['start_time'],
                        $booking['end_time'],
                    ])
                    ->columns(2),

                Section::make('Dettagli')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->schema([
                        Select::make('status')
                            ->label('Stato')
                            ->enum(AppointmentStatus::class)
                            ->options(fn (?Appointment $record): array => self::statusOptions($record))
                            ->rule(fn (?Appointment $record): Closure => self::statusTransitionRule($record))
                            ->default(AppointmentStatus::Requested)
                            ->saved()
                            ->required()
                            ->hiddenOn('create'),

                        $booking['services'],
                        $booking['price_summary'],
                        $booking['internal_notes'],
                    ]),
            ]);
    }

    /**
     * The coat described by the wizard's flat state (#240): on the
     * appointment form this key is never in the state, so the main
     * surfaces are unaffected. The state can carry the enum instance
     * (hydrated field) or its raw string value (client submission).
     */
    private static function coatFromState(mixed $coat): ?Coat
    {
        if ($coat instanceof Coat) {
            return $coat;
        }

        return is_string($coat) ? Coat::tryFrom($coat) : null;
    }

    /**
     * Keep only services compatible with the given coat, still constrained
     * to the current tenant. Pets without a coat see every service.
     *
     * @param  array<int, int|string>  $serviceIds
     * @return array<int, int|string>
     */
    private static function compatibleServiceIds(array $serviceIds, ?Coat $coat): array
    {
        if ($coat === null) {
            return $serviceIds;
        }

        return self::scopedServices($serviceIds)
            ->filter(fn (Service $service) => $service->coat === null || $service->coat === $coat)
            ->pluck('id')
            ->all();
    }

    /**
     * Create a customer from the inline creation form offered while booking.
     * The tenant comes from the panel context, never from user input, and
     * the creation fails closed without one. It is assigned outside of the
     * fillable attributes on purpose: mass assignment must never control
     * tenancy.
     *
     * @param  array<string, mixed>  $data
     */
    private static function createCustomer(array $data): Customer
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            self::haltInlineCreation();
        }

        // Quarta superficie di scrittura del campo Geocoder (re-review r2,
        // #279): senza la normalizzazione di AddressState — stessa fonte
        // della rule del form — un array structured del JS (o uno state
        // craftato) arrivava al model con una QueryException all'INSERT.
        $data['address'] = AddressState::stringify($data['address'] ?? null);

        $customer = new Customer($data);
        $customer->tenant_id = $tenant->id;
        $customer->save();

        return $customer;
    }

    /**
     * Create a pet for the customer selected in the appointment form. The
     * customer must belong to the current tenant: a forged customer_id from
     * another tenant fails closed, like every other lookup in this form.
     * Tenancy is assigned outside of the fillable attributes on purpose:
     * mass assignment must never control it.
     *
     * @param  array<string, mixed>  $data
     */
    private static function createPet(array $data, mixed $customerId): Pet
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null || blank($customerId)) {
            self::haltInlineCreation();
        }

        $customer = Customer::query()
            ->where('tenant_id', $tenant->id)
            ->find($customerId);

        if ($customer === null) {
            self::haltInlineCreation();
        }

        $pet = new Pet($data);
        $pet->customer_id = $customer->id;
        $pet->tenant_id = $tenant->id;
        $pet->save();

        return $pet;
    }

    /**
     * The groomer must belong to the booted tenant: the select's options
     * are filtered in the UI, but they only constrain what the UI can
     * select (the implicit Select in-rule rides on those same options) —
     * this rule pins the state itself, so the field stays safe if the
     * options ever change or the vendor rule moves (#237). null stays
     * allowed: the groomer is optional. The write boundary for surfaces
     * that bypass the form is the booking service's own guard.
     */
    private static function groomerRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null) {
                return;
            }

            /** @var Tenant|null $tenant */
            $tenant = Filament::getTenant();

            if ($tenant === null || ! $tenant->users()->whereKey($value)->exists()) {
                $fail('Il toelettatore selezionato non appartiene a questo salone.');
            }
        };
    }

    /**
     * Stop the inline creation with a generic, actionable message: the
     * modal would otherwise close as a silent no-op. It deliberately says
     * nothing about the cause, so forged cross-tenant attempts learn
     * nothing from the feedback either.
     */
    private static function haltInlineCreation(): never
    {
        Notification::make()
            ->title('Impossibile completare la creazione')
            ->body('Riprova; se il problema persiste, crea il record dalla sezione dedicata.')
            ->danger()
            ->send();

        throw new Halt;
    }

    private static function pet($petId): ?Pet
    {
        if ($petId === null) {
            return null;
        }

        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        return $tenant === null ? null : Pet::where('tenant_id', $tenant->id)->find($petId);
    }

    private static function petCoat($petId): ?Coat
    {
        return self::pet($petId)?->coat;
    }

    private static function recalculateEndTime(Set $set, Get $get): void
    {
        $serviceIds = $get('services');

        // Un start non interpretabile (state forgiato o rotto) non deve
        // 500are il worker in afterStateUpdated (#325): il ricalcolo viene
        // skippato e l'end_time resta a mano all'operatore — stessa scelta
        // del ramo "no services". Il parse fail-closed è PeriodBound, la
        // stessa fonte dei filtri (#263).
        $startTime = PeriodBound::parse($get('start_time'));

        // Without services the end is not computable: keep the current value
        // in the operator's hands (the field stays enabled and required)
        // instead of clearing it, which the NOT NULL column would reject.
        if ($startTime === null || empty($serviceIds)) {
            return;
        }

        $pet = self::resolvePet($get);
        $services = self::scopedServices($serviceIds);
        $totalMinutes = AppointmentPriceCalculator::totalDuration($services, $pet);

        $set('end_time', $startTime->addMinutes($totalMinutes));
    }

    private static function removeIncompatibleServices(Set $set, Get $get, $petId): void
    {
        $serviceIds = $get('services') ?? [];

        if (empty($serviceIds)) {
            return;
        }

        $coat = self::petCoat($petId);

        // Pets without a coat see every service, so nothing has to be pruned.
        if ($coat === null) {
            return;
        }

        $set('services', self::compatibleServiceIds($serviceIds, $coat));
    }

    /**
     * The pet the current form state describes: on the appointment form it
     * is the selected record, on the first-visit wizard it is a virtual pet
     * built from the size and coat chosen on their own step (#240) — an
     * unsaved model is enough for the price and duration math, which only
     * reads those two attributes.
     */
    private static function resolvePet(Get $get): ?Pet
    {
        return self::pet($get('pet_id'))
            ?? self::virtualPetFromState($get('size'), $get('coat'));
    }

    /**
     * Resolve services by id, constrained to the current tenant. Fails
     * closed: without a tenant in context, no services are returned.
     *
     * @param  array<int, int|string>  $serviceIds
     * @return Collection<int, Service>
     */
    private static function scopedServices(array $serviceIds): Collection
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return Service::where('tenant_id', $tenant->id)->whereIn('id', $serviceIds)->get();
    }

    /**
     * Statuses offered by the form, derived from the same predicate that
     * validates them, so options and enforcement cannot drift: on creation
     * only the machine's initial statuses; while editing the current
     * status plus the reachable ones.
     *
     * @return array<string, string>
     */
    private static function statusOptions(?Appointment $record): array
    {
        $current = $record?->status;

        return collect(array_filter(
            AppointmentStatus::cases(),
            fn (AppointmentStatus $status): bool => AppointmentStatus::allows($current, $status),
        ))
            ->mapWithKeys(fn (AppointmentStatus $status): array => [
                $status->value => $status->getLabel(),
            ])
            ->all();
    }

    /**
     * Server-side enforcement of the same rule the options express, so a
     * forged submission cannot skip the state machine. The `null` branch
     * is unreachable through this form since the field is hidden on
     * create: it stays as a defensive net for any surface that might
     * validate against this schema without a record someday.
     */
    private static function statusTransitionRule(?Appointment $record): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $target = AppointmentStatus::tryFromState($value);

            if ($target === null) {
                return; // Non-enum values are rejected by the enum rule.
            }

            if (! AppointmentStatus::allows($record?->status, $target)) {
                $fail($record === null
                    ? 'Lo stato selezionato non è ammesso alla creazione di un appuntamento.'
                    : "Lo stato {$target->getLabel()} non è raggiungibile da {$record->status->getLabel()}.");
            }
        };
    }

    /**
     * @param  array<int, int|string>  $serviceIds
     */
    private static function summarizeServices(array $serviceIds, ?Pet $pet): string
    {
        if (empty($serviceIds)) {
            return '—';
        }

        $services = self::scopedServices($serviceIds);

        if ($services->isEmpty()) {
            return '—';
        }

        $totalPrice = 0;
        $totalDuration = 0;
        $lines = [];

        foreach ($services as $service) {
            $price = AppointmentPriceCalculator::resolvePrice($service, $pet);
            $duration = AppointmentPriceCalculator::resolveDuration($service, $pet);
            $totalPrice += $price;
            $totalDuration += $duration;
            $lines[] = "{$service->name}: ".Money::formatCents($price)." ({$duration} min)";
        }

        $lines[] = 'Totale: '.Money::formatCents($totalPrice)." — Durata: {$totalDuration} min";

        return implode(' · ', $lines);
    }

    private static function virtualPetFromState(mixed $size, mixed $coat): ?Pet
    {
        $sizeEnum = $size instanceof Size ? $size : (is_string($size) ? Size::tryFrom($size) : null);
        $coatEnum = self::coatFromState($coat);

        if ($sizeEnum === null && $coatEnum === null) {
            return null;
        }

        return new Pet([
            'size' => $sizeEnum,
            'coat' => $coatEnum,
        ]);
    }
}
