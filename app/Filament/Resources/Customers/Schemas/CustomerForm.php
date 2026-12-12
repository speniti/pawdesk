<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Support\DialCodes;
use App\Support\PhoneNumber;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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

                        // The fused prefix + number pair keeps both on one
                        // row, the idiom for phone selectors.
                        FusedGroup::make([
                            $essentials['phone_country'],
                            $essentials['phone'],
                        ]),

                        Geocoder::make('address')
                            ->label('Indirizzo')
                            ->country('it')
                            ->prefixIcon(Heroicon::OutlinedMap)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Note')
                    ->collapsed()
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->schema([
                        Textarea::make('notes')
                            ->hiddenLabel(),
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
            'first_name' => TextInput::make('first_name')
                ->label('Nome')
                ->required()
                ->maxLength(255),

            'last_name' => TextInput::make('last_name')
                ->label('Cognome')
                ->required()
                ->maxLength(255),

            // Optional (#223): minimum data at first contact. The unique
            // rule is skipped for null by the nullable declaration, and the
            // composite index treats NULLs as distinct. A cleared field
            // dehydrates to NULL (never to ''), so null and empty cannot
            // diverge in the index or in whereNull reporting.
            'email' => TextInput::make('email')
                ->label('Email')
                ->email()
                ->nullable()
                ->maxLength(255)
                ->dehydrateStateUsing(fn ($state) => blank($state) ? null : $state)
                ->unique(
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', Filament::getTenant()->getKey())
                ),

            // The country selector (#230) frees the operator from knowing
            // the ITU dial codes: the visible Italian default covers the
            // common case and the stored number stays canonical E.164.
            'phone_country' => Select::make('phone_country')
                ->label('Prefisso')
                ->options(DialCodes::options())
                ->searchable()
                ->preload()
                ->live()
                ->default('IT')
                ->dehydrated(false),

            'phone' => TextInput::make('phone')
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

                    if ($get('phone_country') === null) {
                        $fail('Seleziona il paese per il prefisso del numero.');

                        return;
                    }

                    // Digits and a country are fine: the composition exceeded
                    // the E.164 length limit for that prefix.
                    $fail('Il numero è troppo lungo per il prefisso selezionato.');
                }),
        ];
    }
}
