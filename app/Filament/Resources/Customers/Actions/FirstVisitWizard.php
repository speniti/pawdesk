<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\Pets\Schemas\PetForm;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Services\AppointmentBookingService;
use App\Support\AddressState;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Component;
use Peniti\FilamentCalendar\Widgets\Calendar;

/**
 * The first-visit wizard (M4, #240) as a slide-over action (rework ruling
 * on #240, 14/12/2026; ruling 2, same day): customer, pet and the first
 * appointment in one save, mounted from the calendar toolbar — the surface
 * where a new client actually enters the salon, live on the phone. The
 * customers page records anagraphic data only (the plain create form), so
 * the calendar is this wizard's single surface. The slide-over is the
 * container of every other booking surface: the calendar stays visible
 * behind it and no redirect is needed — the booked appointment lands on
 * the grid.
 *
 * Every step after the first is optional: "solo anagrafica" stays a
 * first-class outcome. The vendor wizard marks skippable steps server-side
 * only — a skippable wizard is visually indistinguishable from a mandatory
 * one — so the optionality is carried by the visible signals instead: the
 * in-step notices at the top of the optional steps' bodies, the conditional
 * required rules (an empty pet step passes validation) and the
 * outcome-specific success notification. All three were the missing
 * affordance the product owner flagged on the first implementation ("non
 * c'è più la possibilità di creare solo un cliente").
 *
 * Navigator note (ui-designer consultations, 14-15/12/2026): the step
 * headers carry icon + label only, no descriptions — with descriptions the
 * navigator overflows the 576px slide-over (three text columns at 240px
 * cap ≈ 1032px) and renders the horizontal scrollbar the product owner
 * rejected, and the mandatory customer step would make the cards
 * non-uniform (it cannot carry a "facoltativo" description). The notices
 * inside the optional steps' bodies put the signal where the compile-or-
 * skip decision happens; before entering, the toolbar tooltip covers the
 * preview. The modal carries no description either (it would wrongly
 * include the mandatory customer step).
 *
 * Gate note: authorize('create', Customer::class) pins the customer as the
 * root capability of the flow (the pet and the appointment are created as
 * a consequence of it). The action has no record, so the ability resolves
 * directly against CustomerPolicy::create. Deliberately NOT aligned with
 * BookAppointment's #332 pin: per ruling #240 the customer capability
 * stays the wizard's gate even if the appointment policy ever diverges
 * (accepted implicit link — today the predicates are identical, staff +
 * tenant membership). The toolbar test
 * (AppointmentCalendarToolbarTest, wizard keeps the customer gate) pins
 * this ruling at ACTION level through assertActionVisible → isAuthorized:
 * re-aligning this authorize without re-taking the ruling fails there.
 */
class FirstVisitWizard extends Action
{
    public static function make(?string $name = 'newCustomer'): static
    {
        // The name is load-bearing: it is the FullCalendar toolbar token
        // (vendor customButtons() maps action name → button), and the
        // JavaScript mounts the action by that exact name.
        if ($name !== 'newCustomer') {
            throw new InvalidArgumentException('Il nome dell\'azione wizard deve restare "newCustomer".');
        }

        return parent::make($name)
            ->label('Nuovo cliente')
            ->icon(Heroicon::OutlinedUserPlus)
            // The only channel that crosses the FullCalendar custom-button
            // rendering (the plugin maps hint = tooltip): it is what
            // differentiates this surface from the customers page's
            // same-named plain form (ruling 2), stating both the content
            // and the optionality without renaming the button (ui/ux
            // consultation, 15/12/2026).
            ->tooltip('Registra anagrafica, animale e primo appuntamento — ultimi due facoltativi')
            ->modalHeading('Nuovo cliente')
            ->modalSubmitActionLabel('Registra')
            ->slideOver()
            ->modalWidth(Width::ExtraLarge)
            ->authorize('create', Customer::class)
            // The steps closure (not a plain array) pins the schema model to
            // the customer: the action carries no record, so the mounted
            // schema would otherwise have no model at all — the same
            // explicit-model idiom BookAppointment uses for its record-less
            // surfaces. Defensive today (the booking step's selects resolve
            // options from closures, not from the model), load-bearing the
            // day any component starts resolving against the schema model.
            ->steps(function (Schema $schema): array {
                $schema->model(Customer::class);

                // Optional steps: the schema validates every step at
                // submission (the vendor does not exclude unvisited steps),
                // so the pet fields are only required when the operator
                // actually started describing a pet — the name is the intent
                // marker. Selecting services is the animal's intent marker
                // too: both halves of a booking must be describable, or the
                // submission is rejected, so booking input can never be
                // silently dropped with the pet missing.
                $customer = CustomerForm::essentialComponents();
                $pet = PetForm::essentialComponents();

                $pet['name']->required(fn (Get $get): bool => filled($get('services')));
                $pet['species']->required(fn (Get $get): bool => filled($get('name')) || filled($get('services')));
                $pet['size']->required(fn (Get $get): bool => filled($get('name')) || filled($get('services')));

                // The end time is computed by the booking service from the
                // services: in the wizard it is display-only (the manual end
                // of a serviceless booking remains a calendar operation), so
                // it is neither required nor dehydrated.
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

                    Step::make('Pet')
                        ->icon(Heroicon::OutlinedHeart)
                        ->schema([
                            // The optional-step notice lives at the top of
                            // the step body, not in the navigator: three
                            // description columns overflow the slide-over
                            // (scrollbar) and the mandatory customer step
                            // cannot carry one, breaking the uniformity
                            // (ui-designer consultation, 15/12/2026). Here
                            // the signal sits where the compile-or-skip
                            // decision happens. TextEntry with a fixed
                            // state is the v5 idiom for display-only text
                            // inside a form (Placeholder is deprecated).
                            TextEntry::make('pet_optional_notice')
                                ->state('Facoltativo — puoi registrare solo l\'anagrafica.')
                                ->hiddenLabel()
                                ->color('gray')
                                ->columnSpanFull(),

                            ...array_values($pet),
                            PetForm::coatComponent(),
                        ]),

                    Step::make('Prenotazione')
                        ->icon(Heroicon::OutlinedCalendarDays)
                        ->schema([
                            TextEntry::make('booking_optional_notice')
                                ->state('Facoltativa — puoi registrare solo anagrafica e animale.')
                                ->hiddenLabel()
                                ->color('gray')
                                ->columnSpanFull(),

                            ...array_values($booking),
                        ]),
                ];
            })
            // Optional, not skippable: the two are different vendor switches.
            // Skipping would only remove the per-step validation from the
            // Next buttons, which means a submission error on the customer
            // step would surface with no visible feedback on whatever step
            // the operator is on (the vendor has no jump-to-error logic).
            // With the optionality already encoded in the conditional
            // required() rules, keeping the Next validation on is strictly
            // better UX for the same outcomes.
            ->skippableSteps(false)
            ->action(function (array $data): void {
                [$customer, $pet, $appointment] = self::saveFirstVisit($data);

                // One flow, three declared outcomes: the notification names
                // what actually happened, so saving without a pet or without
                // a booking is never a silent or surprising result.
                Notification::make()
                    ->success()
                    ->title(match (true) {
                        $appointment !== null => 'Cliente, animale e appuntamento registrati',
                        $pet !== null => 'Cliente e animale registrati',
                        default => 'Cliente registrato',
                    })
                    ->body(match (true) {
                        // The appointment only ever exists with its pet in
                        // scope (the write order below guarantees it).
                        $appointment !== null && $pet !== null => 'Prima visita di '.$pet->name.' — '.$appointment->start_time->format('d/m/Y H:i'),
                        $pet !== null => 'Animale: '.$pet->name,
                        default => null,
                    })
                    ->send();
            })
            ->after(function (Component $livewire): void {
                // The calendar toolbar is this wizard's only surface: the
                // freshly booked appointment must appear on the grid
                // immediately — the same contract the create action has via
                // the plugin (vendor configureCreateAction refreshes after
                // save). Component-typed injection with an instanceof check:
                // the framework would container-resolve a Calendar typed
                // parameter on a non-calendar surface.
                if ($livewire instanceof Calendar) {
                    $livewire->refreshEvents();
                }
            });
    }

    /**
     * One save, three records: customer, optional pet, optional first
     * appointment. Tenancy is assigned outside of the fillable attributes
     * on purpose: mass assignment must never control it. The booking goes
     * through the shared service, so the pivot, the pricing and the pair
     * guard are identical to every other booking surface.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Customer, 1: ?Pet, 2: ?Appointment}
     *
     * @throws Halt when the panel provides no tenant — a misconfigured
     *              caller, never a production state. The Halt is raised
     *              before any write opens the transaction, so nothing is
     *              ever pending when the vendor catches it to stop the
     *              action; a Halt raised inside the transaction (the
     *              booking service guards) rolls the whole save back via
     *              DB::transaction itself.
     */
    private static function saveFirstVisit(array $data): array
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            // Fail closed like every other creation surface: the panel
            // always provides a tenant, so this is a misconfigured caller.
            Notification::make()
                ->title('Impossibile completare la registrazione')
                ->danger()
                ->send();

            throw new Halt;
        }

        return DB::transaction(function () use ($data, $tenant): array {
            $customer = new Customer(collect($data)->only([
                'first_name',
                'last_name',
                'email',
                'phone',
                'notes',
            ])->all());
            $customer->tenant_id = $tenant->id;

            // The geocoder synth produces an array state, but a crafted
            // request can put anything under the key (#279): AddressState
            // è la stessa fonte della rule del form — le shape malformate
            // degradano a null (skip), mai a un 500 che farebbe rollback
            // della transazione uscendo comunque come error page. La
            // variante structured-only rispetta il pin del wizard: una
            // stringa nello state non è mai input atteso qui.
            $customer->address = AddressState::stringifyStructured($data['address'] ?? null);

            $customer->save();

            // The name is the intent marker of the pet step: empty name
            // = the step was skipped.
            if (blank($data['name'] ?? null)) {
                return [$customer, null, null];
            }

            $pet = new Pet(collect($data)->only([
                'name',
                'species',
                // The breed the customer volunteers on the phone (#276): the
                // field is descriptive only (no pricing, no rules) and must
                // survive the whitelist like the rest of the schema.
                'breed',
                'sex',
                'size',
                'coat',
            ])->all());
            $pet->customer_id = $customer->getKey();
            $pet->tenant_id = $tenant->id;
            $pet->save();

            // Services are the intent marker of the booking step: no
            // services, no booking — and a serviceless booking remains a
            // calendar operation.
            if (blank($data['services'] ?? null)) {
                return [$customer, $pet, null];
            }

            $appointment = app(AppointmentBookingService::class)->create([
                'customer_id' => $customer->getKey(),
                'pet_id' => $pet->getKey(),
                'start_time' => $data['start_time'] ?? now(),
                'services' => $data['services'],
                'user_id' => $data['user_id'] ?? null,
                'internal_notes' => $data['internal_notes'] ?? null,
            ]);

            return [$customer, $pet, $appointment];
        });
    }
}
