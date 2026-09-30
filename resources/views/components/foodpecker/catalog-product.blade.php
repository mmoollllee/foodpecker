@props([
    /** @var \App\Models\Product $product */
    'product',
    /** @var \App\Services\Estimates\ProductEstimate|null $estimate What the product costs in the round — otherwise the cheapest list price shows. */
    'estimate' => null,
    /** Who wants how much, e.g. "Gruppe: 12–18 kg". */
    'demand' => null,
    'selected' => false,
    /** The wrapping tag: a label makes the whole tile toggle a checkbox inside it. */
    'as' => 'div',
])

@php
    /** @var \App\Models\Product $product */
    $unit = $product->unitLabel();
    $perUnit = $estimate?->pricePerUnitCents()
        ?? $product->priceTiers->map(fn ($tier) => $tier->pricePerUnit() * 100)->min();
@endphp

{{-- A product of a catalog to browse: the cart's and the one a round is put together from. --}}
<{{ $as }} {{ $attributes->class([
    'flex gap-3 rounded-xl border p-3',
    'border-primary-500/50 bg-primary-500/5' => $selected,
    'border-gray-200 dark:border-white/10' => ! $selected,
]) }}>
    <div class="h-16 w-16 shrink-0 overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5">
        @if ($product->imageUrl())
            <img src="{{ $product->imageUrl() }}" alt="" class="h-full w-full object-cover" loading="lazy" />
        @else
            <div class="flex h-full w-full items-center justify-center text-lg font-semibold text-gray-400">{{ $product->initials() }}</div>
        @endif
    </div>

    <div class="min-w-0 flex-1">
        <div class="font-medium leading-tight">{{ $product->name }}</div>
        <div class="truncate text-xs text-gray-500">{{ $product->supplier?->name }} · {{ $product->distributionLabel() }}</div>

        @if ($perUnit !== null || filled($demand))
            <div class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                @if ($perUnit !== null)
                    <span class="font-medium tabular-nums">{{ $estimate ? '≈' : 'ab' }} {{ number_format($perUnit / 100, 2, ',', '.') }} € / {{ $unit }}</span>
                @endif
                @if (filled($demand))
                    {{ $perUnit !== null ? '·' : '' }} {{ $demand }}
                @endif
            </div>
        @endif

        {{ $slot }}

        @isset($footer)
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                {{ $footer }}
            </div>
        @endisset
    </div>
</{{ $as }}>
