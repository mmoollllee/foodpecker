@php
    use App\Models\CartItem;
    use App\Models\RoundSupplier;

    /** @var \App\Models\Round $round */
    /** @var \App\Enums\RoundPhase $phase */
    $suppliers = $this->feedbackSuppliers();
    $records = $round->roundSuppliers->keyBy('supplier_id');
    $asked = $suppliers->filter(fn ($supplier): bool => $records->get($supplier->id)?->inquired_at !== null || $records->get($supplier->id)?->hasResponded())->count();
    $answered = $suppliers->filter(fn ($supplier): bool => (bool) $records->get($supplier->id)?->hasResponded())->count();
    $leadDraft = $round->leadDraft();
    // Everybody but the lead may help the packages add up in the lead's draft.
    $openPackages = $leadDraft && ! $this->canEditProposal($leadDraft)
        ? $leadDraft->items->filter(fn ($item) => ! $item->isDropped() && $item->overhang() + $item->shortfall() > 0.001)->sortBy(fn ($item) => $item->product?->name)
        : collect();
@endphp

<x-foodpecker.phase-panel :round="$round" :phase="$phase">
    Der Lead fragt bei den Lieferanten Preise und Versandkosten an und trägt ihre Rückmeldungen ein. Der Bestellvorschlag rechnet sich dabei von selbst neu — Mengen lassen sich pro Person anpassen. Oben rechts geht er zur Abstimmung.

    <x-slot name="actions">
        <x-foodpecker.action :action="$this->createProposalAction" />
    </x-slot>

    <x-slot name="details">
        @if ($suppliers->isNotEmpty())
            <div class="mt-4 flex flex-wrap gap-2 text-xs">
                <span @class([
                    'inline-flex items-center gap-1 rounded-full px-2.5 py-1 font-medium',
                    'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' => $asked === $suppliers->count(),
                    'bg-gray-100 text-gray-600 dark:bg-white/5 dark:text-gray-300' => $asked < $suppliers->count(),
                ])>Angefragt {{ $asked }}/{{ $suppliers->count() }}</span>
                <span @class([
                    'inline-flex items-center gap-1 rounded-full px-2.5 py-1 font-medium',
                    'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' => $answered === $suppliers->count(),
                    'bg-amber-500/10 text-amber-700 dark:text-amber-300' => $answered < $suppliers->count(),
                ])>Rückmeldungen {{ $answered }}/{{ $suppliers->count() }}</span>
            </div>

            <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-2">
                @foreach ($suppliers as $supplier)
                    @include('filament.rounds.partials.supplier-card', ['supplier' => $supplier, 'record' => $records->get($supplier->id)])
                @endforeach
            </div>
        @endif

        @if ($openPackages->isNotEmpty())
            <div class="mt-4 rounded-lg border border-sky-500/30 bg-sky-500/5 p-3 text-sm">
                <p class="font-medium text-sky-800 dark:text-sky-200">Hilf mit, dass die Gebinde aufgehen</p>
                <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">Was übrig bleibt, zahlen alle mit, die aus dem geöffneten Gebinde etwas bekommen. Nimm den Rest dazu — oder gib etwas ab, wenn dafür ein Gebinde wegfallen kann. Foodpecker lässt nur Änderungen zu, mit denen es besser aufgeht.</p>
                <ul class="mt-2 divide-y divide-sky-500/10">
                    @foreach ($openPackages as $item)
                        @php
                            $unit = $item->product?->unitLabel();
                            $mine = $this->myAllocation($item);
                        @endphp
                        <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-1.5">
                            <span class="min-w-0">
                                <span class="font-medium">{{ $item->product?->name }}</span>
                                <span class="text-xs text-gray-500">
                                    · {{ $item->describePackages() }}
                                    · {{ $item->overhang() > 0.001 ? CartItem::formatAmount($item->overhang(), $unit).' übrig' : 'es fehlen '.CartItem::formatAmount($item->shortfall(), $unit) }}
                                    @if ($mine)
                                        · du: {{ CartItem::formatAmount((float) $mine->quantity, $unit) }}
                                    @endif
                                </span>
                            </span>
                            <span class="flex items-center gap-2">
                                <x-foodpecker.action :action="($this->adjustShareAction)(['item' => $item->id])" />
                                <x-foodpecker.action :action="($this->withdrawShareAction)(['item' => $item->id])" />
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @include('filament.rounds.partials.proposals', ['round' => $round])
    </x-slot>
</x-foodpecker.phase-panel>
