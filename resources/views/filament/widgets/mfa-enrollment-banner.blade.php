{{-- Il wrapper nativo `x-filament-widgets::widget` è l'UNICO che traduce
     columnSpan ('full' nel widget class) in classi/variabili grid: senza, il
     div finisce auto-piazzato su 1 traccia del grid degli header widgets.
     Il callout e il link sono componenti nativi Filament (fi-callout con
     stile warning/dark-mode gestito dal vendor, niente utility fatte a mano). --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-circle"
        heading="Attiva l'autenticazione a due fattori"
    >
        <x-slot:description>
            Proteggi l'account admin: la casella email è il primo fattore di accesso e la MFA ne copre la compromissione.
            {{-- FQCN esplicito (\Filament\Facades\Filament::), non l'alias `Filament`:
                 l'alias non è registrato in config/app.php e usarlo rompe il runtime. --}}
            @if ($profileUrl = \Filament\Facades\Filament::getProfileUrl())
                <x-filament::link href="{{ $profileUrl }}">vai al profilo</x-filament::link>.
            @endif
        </x-slot:description>
    </x-filament::callout>
</x-filament-widgets::widget>
