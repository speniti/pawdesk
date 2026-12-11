<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Filament\Resources\Pets\PetResource;
use App\Filament\Resources\Pets\Schemas\PetForm;
use App\Models\Pet;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PetsRelationManager extends RelationManager
{
    protected static string|BackedEnum|null $icon = Heroicon::OutlinedHeart;

    protected static ?string $pluralModelLabel = 'Pets';

    protected static string $relationship = 'pets';

    protected static ?string $title = 'Pets';

    public function isReadOnly(): bool
    {
        // The customer page is the front desk workspace, not a read-only
        // view: adding pets there is exactly the flow this manager exists
        // for. The panel default (read-only relation managers on view
        // pages) would hide every creation action.
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('species')
                    ->label('Specie')
                    ->badge()
                    ->sortable(),

                TextColumn::make('breed')
                    ->label('Razza')
                    ->searchable()
                    ->default('-'),

                TextColumn::make('size')
                    ->label('Taglia')
                    ->badge()
                    ->sortable(),

                TextColumn::make('sex')
                    ->label('Sesso')
                    ->badge()
                    ->sortable(),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('view')
                        ->label('Visualizza')
                        ->icon(Heroicon::OutlinedEye)
                        ->url(fn ($record): string => PetResource::getUrl('view', ['record' => $record])),
                    Action::make('edit')
                        ->label('Modifica')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->url(fn ($record): string => PetResource::getUrl('edit', ['record' => $record])),
                ]),
            ])
            ->emptyStateHeading('Nessun animale associato')
            ->emptyStateDescription('Questo cliente non ha ancora animali registrati.')
            ->emptyStateIcon(PetResource::getNavigationIcon())
            ->emptyStateActions([$this->createPetAction()])
            // v5 wires relation manager actions through the table itself:
            // the component-level headerActions() hook is not consumed.
            ->headerActions([$this->createPetAction()]);
    }

    /**
     * The owner is picked up automatically from the manager's relationship;
     * the modal only asks for the fields the operator must know, consistent
     * with the inline creation offered while booking an appointment. The
     * explicit model is required: without it the manager's action
     * authorization cannot resolve the gate and hides the action. The
     * slide-over mirrors the appointment surfaces on the dashboard.
     */
    private function createPetAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Nuovo pet')
            ->model(Pet::class)
            ->slideOver()
            ->modalWidth(Width::ExtraLarge)
            ->createAnother(false)
            ->schema([...array_values(PetForm::essentialComponents()), PetForm::coatComponent()]);
    }
}
