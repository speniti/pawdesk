{{--
  Override della vista del plugin (speniti/filament-calendar
  `widgets/overview.blade.php`, Filament Calendar 1.x, #265): il
  contenitore del calendario è wire:ignore, quindi il polling a re-render
  di Filament non ricaricherebbe nulla. Il poll a CHIAMATA DI METODO
  (precedente nativo Filament: chart-widget.blade.php `wire:poll=
  "updateChartData"`) invoca refreshEvents(), che dispatcha l'evento
  filament-calendar--refresh già ascoltato dal JS del plugin: gli eventi si
  ricaricano senza toccare vista e range correnti.

  CHECK-UP AGGLI UPGRADE DEL PLUGIN: se il vendor modifica questa vista
  (placeholder, asset Alpine, modali), la copia qui sotto va allineata —
  la convenzione views/vendor/ di Laravel non avvisa sui drift.
--}}
@php
  use Filament\Support\Facades\FilamentAsset;
  use Filament\Support\Facades\FilamentColor;
  use Illuminate\Support\Arr;

  $aspectRatio = $options['aspectRatio'];
@endphp

<!--suppress HtmlUnknownAttribute, RequiredAttributes -->
<x-filament-widgets::widget wire:poll.30s="refreshEvents">
  <x-filament::section style="aspect-ratio: {{ $aspectRatio }};">
    <div
      wire:ignore
      style="aspect-ratio: {{ $aspectRatio }};"
      class="grid w-full place-items-center"
      x-filament-calendar-placeholder
    >
      <div
        class="fi-ta-empty-state-icon-ctn mb-4 rounded-full bg-gray-100 p-3 dark:bg-gray-500/20"
      >
        <x-filament::icon
          icon="heroicon-o-calendar-date-range"
          class="fi-ta-empty-state-icon h-6 w-6 text-gray-500 dark:text-gray-400"
        />
      </div>
    </div>

    <div
      x-load
      x-load-src="{{ FilamentAsset::getAlpineComponentSrc('calendar', 'speniti/filament-calendar') }}"
      x-data="calendar(@js($options, JSON_THROW_ON_ERROR))"
      x-ignore
      wire:ignore
      class="flex-1"
    ></div>
  </x-filament::section>

  <x-filament-actions::modals />
</x-filament-widgets::widget>
