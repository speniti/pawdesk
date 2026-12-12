<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Support\PhoneNumber;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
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
                        $essentials['phone'],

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
     * @return array<string, TextInput>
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

            'phone' => TextInput::make('phone')
                ->label('Telefono')
                // tel() injects its own regex that rejects formats like
                // "(+39) ...": the real validation is the normalized E.164
                // rule below, so the built-in one is reduced to an
                // always-true pattern. tel() itself is kept for the mobile
                // keyboard.
                ->tel()
                ->telRegex('/^.*$/u')
                ->required()
                ->maxLength(50)
                // Validate the normalized form so the operator can type the
                // number with the separators they have on the caller ID; the
                // same helper then stores exactly what was validated (#227).
                ->dehydrateStateUsing(fn ($state) => PhoneNumber::normalize($state))
                ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                    $normalized = PhoneNumber::normalize($value);

                    if ($normalized === null || ! preg_match('/^\+[1-9]\d{6,14}$/', $normalized)) {
                        $fail('Inserisci il numero in formato internazionale (E.164), es. +393331234567.');
                    }
                }),
        ];
    }
}
