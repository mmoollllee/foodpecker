@php
    use App\Models\CartItem;
    use App\Services\Money\Money;
    use App\Services\Rounds\DeliveryCorrections;

    /** @var \App\Models\Round $round */
    $final = $this->finalOrder();
    $editable = $this->canCorrectDeliveries();
    $items = $final?->items->reject(fn ($item) => $item->isDropped())->sortBy(fn ($item) => [$item->product?->supplier?->name, $item->product?->name]) ?? collect();
    $corrected = $items->filter(fn ($item) => $item->hasDeliveryCorrection());
    $myId = $this->currentUser()->id;
    $corrections = app(DeliveryCorrections::class);
@endphp

@if ($final && ($editable || $corrected->isNotEmpty()))
    <x-filament::section
        class="mt-4"
        heading="Lieferdifferenzen"
        :description="$editable
            ? 'Kam weniger an als bestellt, oder etwas Falsches? Trag es pro Position ein — Foodpecker verteilt, was fehlt, und rechnet aus, was jede Person zurückbekommt.'
            : 'Was nicht wie bestellt ankam — und was du dafür zurückbekommst.'"
        collapsible
        :collapsed="$corrected->isEmpty()"
        compact
    >
        @if ($corrected->isEmpty())
            <p class="text-sm text-gray-500">Bisher ist alles wie bestellt angekommen.</p>
        @else
            <ul class="space-y-3 text-sm">
                @foreach ($corrected as $item)
                    @php
                        $unit = $item->product?->unitLabel();
                        $affected = $item->allocations->filter(fn ($allocation) => (float) $allocation->quantity > 0 && ($editable || $allocation->missingQuantity() > 0.0005 || (int) $allocation->user_id === $myId));
                    @endphp
                    <li class="rounded-lg border border-amber-500/30 bg-amber-500/5 p-3" wire:key="delivery-{{ $item->id }}-{{ $item->updated_at?->getTimestamp() }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <span class="font-medium">{{ $item->product?->name }}</span>
                                <span class="text-xs text-gray-500">
                                    · {{ CartItem::formatAmount($item->deliveredQuantity(), $unit) }} von {{ CartItem::formatAmount($item->totalQuantity(), $unit) }} angekommen
                                </span>
                                @if ($item->delivery_note)
                                    <div class="text-xs text-amber-800 dark:text-amber-200">⚠️ {{ $item->delivery_note }}</div>
                                @endif
                            </div>
                            <x-foodpecker.action :action="($this->recordDeliveryAction)(['item' => $item->id])" />
                        </div>

                        <div class="mt-2 grid gap-x-4 gap-y-2 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($affected as $allocation)
                                @php
                                    $refund = $corrections->refundFor($round, $allocation);
                                    $isMe = (int) $allocation->user_id === $myId;
                                @endphp
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5" wire:key="delivered-{{ $allocation->id }}">
                                    <span @class(['w-20 shrink-0 truncate', 'font-semibold' => $isMe])>{{ $isMe ? 'Du' : $allocation->user?->first_name }}</span>
                                    @if ($editable)
                                        <x-filament::input.wrapper :suffix="$unit" class="w-28 shrink-0">
                                            <x-filament::input
                                                type="text"
                                                inputmode="decimal"
                                                :value="CartItem::toInputString($allocation->deliveredQuantity())"
                                                wire:change="updateDeliveredFor({{ $item->id }}, {{ $allocation->user_id }}, $event.target.value)"
                                                :aria-label="'Bekommt '.$allocation->user?->first_name"
                                            />
                                        </x-filament::input.wrapper>
                                    @else
                                        <span class="tabular-nums">{{ CartItem::formatAmount($allocation->deliveredQuantity(), $unit) }}</span>
                                    @endif
                                    <span class="text-xs text-gray-500">
                                        statt {{ CartItem::formatAmount((float) $allocation->quantity, $unit) }}
                                        @if ($refund > 0)
                                            · {{ Money::format($refund) }} zurück
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($editable)
            <details class="mt-3 text-sm">
                <summary class="cursor-pointer select-none text-primary-600 dark:text-primary-400">Differenz bei einer anderen Position eintragen</summary>
                <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($items->reject(fn ($item) => $item->hasDeliveryCorrection()) as $item)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-1.5">
                            <span class="min-w-0">
                                {{ $item->product?->name }}
                                <span class="text-xs text-gray-500">· {{ $item->product?->supplier?->name }} · {{ CartItem::formatAmount($item->totalQuantity(), $item->product?->unitLabel()) }}</span>
                            </span>
                            <x-foodpecker.action :action="($this->recordDeliveryAction)(['item' => $item->id])" />
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </x-filament::section>
@endif
