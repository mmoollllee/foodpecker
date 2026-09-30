@php
    use App\Enums\QuantityMode;
    use App\Enums\RoundPhase;
    use App\Models\CartItem;
    use App\Services\Money\Money;

    /** @var \App\Models\Round|null $running */
    $userId = auth()->id();
    $chip = fn (CartItem $item): string => $item->quantity_mode === QuantityMode::Exact
        ? 'bg-sky-500/10 text-sky-700 dark:text-sky-300'
        : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300';
@endphp

<x-filament-panels::page>
    @if ($running)
        <div class="rounded-xl border border-gray-200 p-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
            @if ($running->phase === RoundPhase::Shopping)
                <a href="{{ $runningUrl($running) }}" class="font-medium text-primary-600 underline dark:text-primary-400">„{{ $running->title }}“</a>
                kauft gerade ein. Hier steht, was sie nicht übernehmen konnte — es wartet auf die nächste Runde.
            @else
                <a href="{{ $runningUrl($running) }}" class="font-medium text-primary-600 underline dark:text-primary-400">„{{ $running->title }}“</a>
                läuft noch (Phase „{{ $running->phase->getLabel() }}“). Was hier steht, kommt in die Runde danach — vorbereiten lässt sie sich schon.
            @endif
        </div>
    @endif

    @forelse ($suppliers as $supplier)
        <x-filament::section :heading="$supplier['name']">
            <x-slot name="description">
                {{ $supplier['people'] === 1 ? '1 Person' : $supplier['people'].' Personen' }}
                · ≈ {{ Money::format($supplier['goods_cents']) }} Warenwert
            </x-slot>

            <div class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($supplier['products'] as $entry)
                    @php
                        $product = $entry['product'];
                        $unit = $product?->unitLabel();
                        $min = $entry['items']->sum(fn (CartItem $item): float => $item->effectiveMin());
                        $max = $entry['items']->sum(fn (CartItem $item): float => $item->effectiveMax());
                        $productEstimate = $entry['estimate'];
                    @endphp

                    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 py-3" wire:key="next-round-product-{{ $product?->id }}">
                        <div class="min-w-0 flex-1">
                            <div class="font-medium">
                                {{ $product?->name ?? '—' }}
                                @if ($product?->trashed())
                                    <span class="text-xs font-normal text-gray-400">(archiviert)</span>
                                @endif
                            </div>
                            <div class="text-xs text-gray-500">
                                Zusammen {{ CartItem::formatRange($min, $max, $unit) }}
                                @if ($productEstimate && ! $productEstimate->distribution->mix->isEmpty())
                                    · ≈ {{ $productEstimate->distribution->mix->describe() }}
                                @endif
                                @if ($productEstimate && $productEstimate->freeQuantity() > 0.001)
                                    · <span class="font-medium text-amber-700 dark:text-amber-300">noch {{ CartItem::formatAmount($productEstimate->freeQuantity(), $unit) }} frei</span>
                                @endif
                            </div>

                            <div class="mt-2 flex flex-wrap gap-1.5">
                                @foreach ($entry['items'] as $item)
                                    @php $isMine = (int) $item->user_id === (int) $userId; @endphp
                                    <span
                                        x-tooltip="{ content: @js(collect([$item->user?->fullName(), $item->notes ? '„'.$item->notes.'“' : null])->filter()->implode(' · ')), theme: $store.theme }"
                                        @class([
                                            'inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs',
                                            $chip($item),
                                            'ring-1 ring-primary-500/50' => $isMine,
                                        ])
                                    >
                                        <span class="font-medium">{{ $isMine ? 'Du' : ($item->user?->first_name ?? '—') }}</span>
                                        {{ $item->summary() }}
                                    </span>
                                @endforeach
                            </div>
                        </div>

                        <div class="whitespace-nowrap text-right text-sm tabular-nums">
                            @if ($productEstimate)
                                ≈ {{ Money::format($productEstimate->distribution->totalPriceCents()) }}
                                @if ($perUnit = $productEstimate->pricePerUnitCents())
                                    <div class="text-xs text-gray-500">{{ number_format($perUnit / 100, 2, ',', '.') }} € / {{ $unit }}</div>
                                @endif
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @empty
        <x-filament::section>
            <div class="py-8 text-center text-gray-500">
                <div class="mb-2 text-3xl">🛒</div>
                <p class="text-sm">
                    In „Mein Warenkorb“ legt jede und jeder hinein, was sie oder er braucht — auch wenn gerade keine Runde einkauft.
                    Beim Start der nächsten Runde kommt es in diese Runde.
                </p>
            </div>
        </x-filament::section>
    @endforelse

    @if ($suppliers->isNotEmpty())
        <p class="text-xs text-gray-500">
            Geschätzt mit den Listenpreisen und den Gebinden, die die Gruppe damit bestellen würde — ohne Aufwandsentschädigung, Vereinsbeitrag und Versand; die kommen mit der Runde dazu.
        </p>
    @endif
</x-filament-panels::page>
