<div {{ $attributes->merge(['class' => 'fi-callout fi-callout-warning rounded-xl bg-warning-50 p-4 dark:bg-warning-950/30']) }}>
    <p class="text-sm text-warning-950 dark:text-warning-50">
        {{-- Il testo passa per {{ }} così l'output è HTML-escaped, come le
             label dei componenti Filament: assertSee() cerca la forma escapata. --}}
        {{ "Attiva l'autenticazione a due fattori per proteggere l'account admin: la casella email è il primo fattore di accesso e la MFA ne copre la compromissione." }}
        <a class="font-semibold underline" href="{{ \Filament\Facades\Filament::getProfileUrl() }}">vai al profilo</a>.
    </p>
</div>
