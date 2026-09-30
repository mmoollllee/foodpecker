@php
    /** @var \App\Models\Round $round */
    /** @var \App\Enums\RoundPhase $phase */
@endphp

<x-foodpecker.phase-panel :round="$round" :phase="$phase">
    Alle überweisen ihren Anteil an den Lead — außerhalb von Foodpecker. Der Lead hakt eingegangene Zahlungen ab, auch Teilbeträge. Bestellt werden kann schon vorher; offene Zahlungen bleiben bis zur Abholung sichtbar.

    <x-slot name="actions">
        <x-foodpecker.action :action="($this->remindAction)(['kind' => 'payment_reminder'])" />
    </x-slot>

    <x-slot name="details">
        @include('filament.rounds.partials.payments', ['round' => $round])
    </x-slot>
</x-foodpecker.phase-panel>
