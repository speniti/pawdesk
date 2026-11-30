<div {{ $attributes->merge(['class' => 'fi-callout fi-callout-warning rounded-xl bg-warning-50 p-4 dark:bg-warning-950/30']) }}>
    <p class="text-sm text-warning-950 dark:text-warning-50">
        {{-- Il testo passa per {{ }}: l'output resta HTML-escaped come nei
             componenti Filament, quindi i valori non possono iniettare markup. --}}
        {{ "Attiva l'autenticazione a due fattori per proteggere l'account admin: la casella email è il primo fattore di accesso e la MFA ne copre la compromissione." }}
        {{-- FQCN esplicito (\Filament\Facades\Filament::), non l'alias `Filament`:
             l'alias non è registrato in config/app.php e usarlo rompe il runtime. --}}
        @if ($profileUrl = \Filament\Facades\Filament::getProfileUrl())
            <a class="font-semibold underline" href="{{ $profileUrl }}">vai al profilo</a>.
        @endif
    </p>
</div>
