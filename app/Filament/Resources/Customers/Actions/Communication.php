<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Enums\PreferredChannel;
use App\Models\Customer;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class Communication extends Action
{
    public static function make(?string $name = 'communication'): static
    {
        $selectable = PreferredChannel::selectable();
        $options = [];
        $icons = [];
        $colors = [];

        foreach ($selectable as $channel) {
            $options[$channel->value] = $channel->getLabel();
            $icons[$channel->value] = $channel->getIcon();
            $colors[$channel->value] = $channel->getColor();
        }

        return parent::make($name)
            ->label('Comunicazione')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->modalHeading('Preferenze Comunicazione')
            ->modalDescription('Modifica il canale di comunicazione preferito per questo cliente.')
            ->modalIcon(Heroicon::OutlinedChatBubbleLeftRight)
            ->modalAlignment(Alignment::Center)
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Modifica')
            ->stickyModalFooter()
            ->modalFooterActionsAlignment(Alignment::Center)
            ->fillForm(fn (Customer $record): array => [
                'preferred_channel' => $record->preferred_channel?->value,
            ])
            ->schema([
                ToggleButtons::make('preferred_channel')
                    ->label('Canale preferito')
                    ->hiddenLabel()
                    ->options($options)
                    ->icons($icons)
                    ->colors($colors)
                    ->default(PreferredChannel::Email->value)
                    ->in(array_keys($options))
                    ->inline()
                    // The Email channel is pointless without an address
                    // (#223): gray it out so the operator picks a channel
                    // that can actually deliver.
                    ->disableOptionWhen(
                        fn (string $value, ?Customer $record): bool => $value === PreferredChannel::Email->value
                            && blank($record?->email)
                    )
                    // Belt for the default-channel case: a customer without
                    // email starts on 'email' and the explicit ->in() above
                    // would still accept it, disabled or not.
                    ->rule(fn (?Customer $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if ($value === PreferredChannel::Email->value && blank($record?->email)) {
                            $fail('Seleziona un canale disponibile: il canale Email richiede un indirizzo email del cliente.');
                        }
                    })
                    ->extraAttributes(['style' => 'justify-content: center'])
                    ->required(),
            ])
            ->action(function (array $data, Customer $record): void {
                $channel = PreferredChannel::from((string) $data['preferred_channel']);

                $record->update(['preferred_channel' => $channel->value]);

                Notification::make()
                    ->success()
                    ->title('Canale di comunicazione aggiornato')
                    ->body("Il canale di comunicazione preferito è stato impostato a {$channel->getLabel()}")
                    ->send();
            });
    }
}
