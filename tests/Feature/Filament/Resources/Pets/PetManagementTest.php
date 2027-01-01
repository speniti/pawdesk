<?php

declare(strict_types=1);

use App\Filament\Components\FailClosedDateTimeStateCast;
use App\Filament\Resources\Pets\Pages\CreatePet;
use App\Filament\Resources\Pets\Pages\EditPet;
use App\Filament\Resources\Pets\Pages\ListPets;
use App\Filament\Resources\Pets\Schemas\PetForm;
use App\Models\Customer;
use App\Models\Pet;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

test('the pet essential components keep the shared field order across surfaces', function () {
    // #276: le essenziali alimentano il form completo, lo step Pet del
    // wizard e entrambe le inline creation — le TRE superfici non-form le
    // propagano con array_values, quindi l'ORDINE delle chiavi È l'ordine
    // di render lì (dopo il nome: Specie → Razza → Sesso → Taglia, ruling
    // #276 per congruenza col form completo e con l'intervista telefonica).
    // Un riordino delle chiavi riordinerebbe ogni superficie in silenzio.
    $essentials = PetForm::essentialComponents();

    // Narrowing per phpstan: getMaxLength() è su TextInput
    // (CanBeLengthConstrained), non sulla Field base delle essenziali.
    $breed = $essentials['breed'];
    assert($breed instanceof TextInput);

    expect(array_keys($essentials))
        ->toBe(['name', 'species', 'breed', 'sex', 'size'])
        // La razza resta opzionale per ruling: nessun required (né
        // condizionale) e la lunghezza allineata alla colonna — un futuro
        // required() silenzioso su questo campo fa fallire questo assert.
        ->and($breed->isRequired())->toBeFalse()
        ->and($breed->getMaxLength())->toBe(255);
});

test('date of birth stays a date-only field with the fail-closed cast', function () {
    // Re-review #325: il wrapper del cast NON deve alterare la semantica del
    // picker. FailClosedDatePicker specchia la relazione vendor
    // DatePicker→DateTimePicker (hasTime() → false): format Y-m-d, nessun
    // input ora in UI. Il flip a datetime passerebbe inosservato ai test
    // funzionali (SQLite permissivo sulla colonna date): questo pin è la
    // sentinella.
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreatePet::class)
        ->assertFormFieldExists('date_of_birth', function (DateTimePicker $field) {
            $casts = array_map(fn ($cast): string => $cast::class, $field->getDefaultStateCasts());

            return ! $field->hasTime()
                && $field->getInternalFormat() === 'Y-m-d'
                && in_array(FailClosedDateTimeStateCast::class, $casts);
        });
});

test('admin can create a pet', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(CreatePet::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'name' => 'Buddy',
            'species' => 'dog',
            'breed' => 'Labrador',
            'sex' => 'm',
            'date_of_birth' => '2020-01-15',
            'size' => 'large',
            'coat' => 'short',
        ])
        ->call('create')
        ->assertNotified();

    $pet = Pet::where('name', 'Buddy')->first();

    expect($pet)->not->toBeNull()
        ->and($pet->species->value)->toBe('dog')
        ->and($pet->customer_id)->toBe($customer->id)
        ->and($pet->customer->first_name)->toBe($customer->first_name);
});

test('admin can update a pet', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditPet::class, ['record' => $pet->id])
        ->fillForm([
            'customer_id' => $pet->customer_id,
            'name' => 'Rocky',
            'species' => $pet->species->value,
            'sex' => $pet->sex->value,
            'size' => $pet->size->value,
        ])
        ->call('save')
        ->assertNotified();

    expect($pet->refresh()->name)->toBe('Rocky');
});

test('admin can delete a pet', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(EditPet::class, ['record' => $pet->id])
        ->callAction('delete')
        ->assertNotified();

    expect(Pet::find($pet->id))->toBeNull();
});

test('pet form requires field', function (string $field) {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    bootFilamentPanelAs($this->admin, $this->tenant);

    $validData = [
        'customer_id' => $customer->id,
        'name' => 'Buddy',
        'species' => 'dog',
        'sex' => 'm',
        'size' => 'medium',
    ];

    Livewire::test(CreatePet::class)
        ->fillForm(array_merge($validData, [$field => null]))
        ->call('create')
        ->assertHasFormErrors([$field]);
})->with(['name', 'species', 'size', 'customer_id']);

test('pets can be searched by owner name', function () {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Mario',
        'last_name' => 'Rossi',
    ]);
    $pet = Pet::factory()->create([
        'customer_id' => $customer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    $otherCustomer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Luca',
        'last_name' => 'Bianchi',
    ]);
    $otherPet = Pet::factory()->create([
        'customer_id' => $otherCustomer->id,
        'tenant_id' => $this->tenant->id,
    ]);

    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListPets::class)
        ->searchTable('Mario')
        ->assertCanSeeTableRecords([$pet])
        ->assertCanNotSeeTableRecords([$otherPet]);
});

test('pets table filters expose enum options', function (string $filter, string $value, string $label) {
    bootFilamentPanelAs($this->admin, $this->tenant);

    Livewire::test(ListPets::class)
        ->assertTableFilterExists($filter, function (SelectFilter $tableFilter) use ($value, $label) {
            $options = $tableFilter->getOptions();

            expect($options)->toHaveKey($value)
                ->and($options[$value])->toBe($label);

            return true;
        });
})->with([
    'specie' => ['species', 'dog', 'Cane'],
    'taglia' => ['size', 'giant', 'Gigante'],
    'manto' => ['coat', 'wire', 'Ruvido'],
]);
