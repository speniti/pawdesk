<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pets\Schemas;

use App\Enums\Coat;
use App\Enums\Gender;
use App\Enums\Size;
use App\Enums\Species;
use App\Filament\Components\FailClosedDateTimePicker;
use App\Models\Customer;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class PetForm
{
    /**
     * The optional coat. Also offered in the inline creation while booking:
     * it drives both the services an appointment can pick (coat-specific
     * ones become visible) and which price variation applies, so knowing
     * it early means correct pricing from the very first visit.
     */
    public static function coatComponent(): Select
    {
        return Select::make('coat')
            ->label('Manto')
            ->options(Coat::class);
    }

    public static function configure(Schema $schema): Schema
    {
        $essentials = self::essentialComponents();

        return $schema
            ->columns(1)
            ->components([
                Section::make('Dati anagrafici')
                    ->icon(Heroicon::OutlinedHeart)
                    ->schema([
                        Select::make('customer_id')
                            ->label('Proprietario')
                            ->relationship(name: 'customer')
                            ->searchable(['first_name', 'last_name'])
                            ->getOptionLabelFromRecordUsing(fn (Customer $record) => "{$record->first_name} {$record->last_name}")
                            ->preload()
                            ->required(),

                        $essentials['name'],

                        FailClosedDateTimePicker::make('date_of_birth')
                            ->label('Data di nascita')
                            ->maxDate(now()),
                    ])
                    ->columns(3),

                Section::make('Caratteristiche fisiche')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        $essentials['species'],

                        $essentials['breed'],

                        $essentials['sex'],

                        $essentials['size'],

                        self::coatComponent(),
                    ])
                    ->columns(3),

                Section::make('Note comportamentali')
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->schema([
                        Textarea::make('behavioral_notes')
                            ->hiddenLabel()
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),

                Section::make('Note sanitarie')
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->schema([
                        Textarea::make('health_notes')
                            ->hiddenLabel()
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * The fields every pet must have. Shared by the full pet form, the
     * wizard's Pet step and both inline creations (booking and relation
     * manager) so the surfaces can never drift apart — the three non-form
     * surfaces spread them with array_values, so the KEY ORDER is the field
     * order there (ruling #276: Nome, poi Specie → Razza → Sesso → Taglia,
     * mirroring the phone interview; the full form pins its own order by
     * key). No conditional rules on `breed`: it is volunteered data (the
     * customer says it), never interrogative, and the optionality signals
     * stay at step level.
     *
     * @return array<string, Field>
     */
    public static function essentialComponents(): array
    {
        return [
            'name' => TextInput::make('name')
                ->label('Nome')
                ->required()
                ->maxLength(255)
                // Nomi interpolati nelle email (#290): newline vietati (#317).
                ->notRegex('/[\r\n]/'),

            'species' => Select::make('species')
                ->label('Specie')
                ->options(Species::class)
                ->required(),

            // Free text, not a breed catalog: crossbreeds ("Barboncino mix")
            // are the real majority and an incomplete list would force the
            // operator into "Altro" mid-call (ruling #276). Descriptive
            // value, no downstream behavior — Select is for fields that
            // drive it (species/size/coat).
            'breed' => TextInput::make('breed')
                ->label('Razza')
                ->maxLength(255),

            'sex' => Select::make('sex')
                ->label('Sesso')
                ->options(Gender::class)
                ->default(Gender::Unknown)
                ->required(),

            'size' => Select::make('size')
                ->label('Taglia')
                ->options(Size::class)
                ->required(),
        ];
    }
}
