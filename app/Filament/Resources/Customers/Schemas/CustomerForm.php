<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Support\AddressState;
use App\Support\DialCodes;
use App\Support\PhoneNumber;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rules\Unique;
use Peniti\FilamentMapbox\Forms\Fields\Geocoder;

class CustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        $essentials = self::essentialComponents();

        return $schema
            ->columns(1)
            ->components([
                Section::make('Dati anagrafici')
                    ->columns(2)
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->schema([
                        $essentials['first_name'],
                        $essentials['last_name'],
                    ]),

                Section::make('Recapiti')
                    ->icon(Heroicon::OutlinedIdentification)
                    ->schema([
                        $essentials['email'],
                        self::phoneGroup($essentials['phone_country'], $essentials['phone']),
                        $essentials['address'],
                    ])
                    ->columns(2),

                Section::make('Note')
                    ->collapsed()
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->schema([
                        $essentials['notes'],
                    ]),
            ]);
    }

    /**
     * The fields every customer must have. Shared by the full customer form
     * and by the inline creation offered while booking an appointment, so
     * the two surfaces can never drift apart.
     *
     * @return array<string, Field>
     */
    public static function essentialComponents(): array
    {
        return [
            'first_name' => self::firstNameComponent(),
            'last_name' => self::lastNameComponent(),
            'email' => self::emailComponent(),
            'phone_country' => self::phoneCountryComponent(),
            'phone' => self::phoneComponent(),
            'address' => self::addressComponent(),
            'notes' => self::notesComponent(),
        ];
    }

    /**
     * The fused prefix + number pair keeps both on one row, the idiom for
     * phone selectors. The group label is the only visible label: the
     * children render inside plain-field-wrappers (sr-only) — which is
     * also why the unknown-prefix hint lives on the group: a child helper
     * text would never render inside the plain wrapper. Shared by every
     * surface that presents the full customer form (the wizard included).
     */
    public static function phoneGroup(Field $countryField, Field $phoneField): FusedGroup
    {
        return FusedGroup::make([$countryField, $phoneField])
            ->label('Telefono')
            ->helperText(fn (Get $get) => $get('phone_country') === null
                && str_starts_with((string) PhoneNumber::strip($get('phone')), '+')
                ? 'Numero internazionale non riconosciuto: scegli il paese o lascia invariato.'
                : null);
    }

    private static function addressComponent(): Field
    {
        // Il Geocoder del plugin estende Field direttamente: NON gode della
        // textualState() implicita che il vendor applica a TextInput e
        // Textarea (#279). Lo state legitimo è DOPPIO: stringa (da DB
        // sull'edit) o array structured (il JS del geocoder scrive
        // l'oggetto indirizzo alla selezione, anche su un record con
        // address NULL). La rule valida la stringificabilità con la
        // STESSA logica dei mutatori (AddressState): le shape malformate
        // falliscono in validazione, mai al model.
        return Geocoder::make('address')
            ->label('Indirizzo')
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! AddressState::isNormalizable($value)) {
                    $fail("L'indirizzo deve essere una stringa o un indirizzo geocodificato.");
                }
            })
            ->country('it')
            ->prefixIcon(Heroicon::OutlinedMap)
            ->columnSpanFull();
    }

    private static function emailComponent(): Field
    {
        // Optional (#223): minimum data at first contact. The unique
        // rule is skipped for null by the nullable declaration, and the
        // composite index treats NULLs as distinct. A cleared field
        // dehydrates to NULL (never to ''), so null and empty cannot
        // diverge in the index or in whereNull reporting.
        return TextInput::make('email')
            ->label('Email')
            ->email()
            ->nullable()
            ->maxLength(255)
            ->dehydrateStateUsing(fn ($state) => blank($state) ? null : $state)
            ->unique(
                ignoreRecord: true,
                modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', Filament::getTenant()->getKey())
            );
    }

    private static function firstNameComponent(): Field
    {
        return TextInput::make('first_name')
            ->label('Nome')
            ->required()
            ->maxLength(255)
            // I nomi finiscono interpolati nelle email (#290): un newline
            // segnerebbe un heading/lista block-level nel body — chiudo alla
            // fonte la classe residua cosmetica (#317).
            ->notRegex('/[\r\n]/');
    }

    private static function lastNameComponent(): Field
    {
        return TextInput::make('last_name')
            ->label('Cognome')
            ->required()
            ->maxLength(255)
            ->notRegex('/[\r\n]/');
    }

    private static function notesComponent(): Field
    {
        return Textarea::make('notes')
            ->label('Note')
            ->hiddenLabel();
    }

    private static function phoneComponent(): Field
    {
        return TextInput::make('phone')
            ->label('Telefono')
            // type('tel') keeps the mobile keyboard without the
            // validation regex that tel() would inject — the real
            // validation is the composed E.164 rule below.
            ->type('tel')
            ->required()
            ->maxLength(50)
            // The selected country shows as an affix and composes the
            // stored E.164 number; the same helper validates what is
            // stored (#227, #230).
            ->prefix(fn (Get $get) => DialCodes::prefix($get('phone_country')))
            // Progressive disclosure (#231): the reveal button appears
            // only while the Italian default is in place; once a
            // different country is picked the selector itself is the
            // affordance and the button disappears.
            ->suffixAction(
                Action::make('revealCountry')
                    ->label('Cambia prefisso')
                    ->icon(Heroicon::OutlinedGlobeEuropeAfrica)
                    ->hidden(fn (Get $get) => $get('phone_country') !== 'IT')
                    ->action(fn (Set $set) => $set('phone_country', null)),
            )
            ->dehydrateStateUsing(fn (Get $get, $state) => PhoneNumber::compose($get('phone_country'), $state))
            ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                // The validation runs on the composed value — the same
                // string the dehydration will store (#227, #230).
                $stripped = PhoneNumber::strip($value);

                if ($stripped === null) {
                    // Only separators: required already covers blank input.
                    $fail('Inserisci il numero dopo il prefisso selezionato.');

                    return;
                }

                $composed = PhoneNumber::compose($get('phone_country'), $value);

                if ($composed !== null && preg_match('/^\+[1-9]\d{6,14}$/', $composed)) {
                    return;
                }

                // Distinguish the operator-facing causes of the failure.
                if (str_starts_with($stripped, '+')) {
                    $fail('Inserisci il numero in formato internazionale (E.164), es. +393331234567.');

                    return;
                }

                if (! preg_match('/^\d{6,15}$/', $stripped)) {
                    $fail('Inserisci solo cifre (da 6 a 15) dopo il prefisso selezionato.');

                    return;
                }

                if (! is_string($get('phone_country'))) {
                    $fail('Seleziona il paese per il prefisso del numero.');

                    return;
                }

                // Digits and a country are fine: the composition exceeded
                // the E.164 length limit for that prefix.
                $fail('Il numero è troppo lungo per il prefisso selezionato.');
            });
    }

    private static function phoneCountryComponent(): Field
    {
        // The country selector (#230) frees the operator from knowing
        // the ITU dial codes: the visible Italian default covers the
        // common case and the stored number stays canonical E.164.
        // Progressive disclosure (#231): it only appears when the value
        // itself differs from Italy — the reveal action empties it,
        // choosing "Italia" hides it again.
        return Select::make('phone_country')
            ->label('Prefisso')
            ->options(DialCodes::options())
            ->searchable()
            ->preload()
            ->live()
            ->default('IT')
            ->dehydrated(false)
            ->hidden(fn (Get $get) => $get('phone_country') === 'IT')
            ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                // Deduplicate the display when the number already starts
                // with the newly chosen dial code: cutting the exact
                // duplicated prefix keeps the recomposed value
                // bit-identical. A different dial (a pasted foreign
                // number) is never touched.
                $raw = $get('phone');

                if (! is_string($raw)) {
                    return;
                }

                $stripped = PhoneNumber::strip($raw);
                $dial = DialCodes::prefix($state);

                if ($stripped === null || $dial === null || ! str_starts_with($stripped, $dial)) {
                    return;
                }

                $position = mb_strpos($raw, $dial);

                // str_starts_with over the raw string: only a prefix in
                // the very head of the input is a true duplicate — the
                // dial appearing later in the raw is never a reason to
                // cut anything.
                if (str_starts_with($raw, $dial) && $position !== false) {
                    $set('phone', mb_trim(mb_substr($raw, $position + mb_strlen($dial))));
                }
            });
    }
}
