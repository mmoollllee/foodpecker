@props([
    /** @var \Illuminate\Support\Collection<int, \App\Enums\ProductCategory> $categories */
    'categories',
    /** @var \Illuminate\Support\Collection<int, \App\Models\Supplier> $suppliers */
    'suppliers',
])

{{-- Search, supplier and category of a catalog, and whether it is grouped by supplier. They read and set `search`, `supplier`, `category` and `bySupplier` of the surrounding Alpine scope. --}}
<div {{ $attributes }}>
    <div @class(['grid gap-2', 'sm:grid-cols-[minmax(0,1fr)_16rem]' => $suppliers->count() > 1])>
        <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
            <x-filament::input type="search" x-model.debounce.300ms="search" placeholder="Produkt oder Lieferant suchen" />
        </x-filament::input.wrapper>

        @if ($suppliers->count() > 1)
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="supplier">
                    <option value="">Alle Lieferanten</option>
                    @foreach ($suppliers as $supplierOption)
                        <option value="{{ $supplierOption->id }}">{{ $supplierOption->name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        @endif
    </div>

    @if ($categories->count() > 1 || $suppliers->count() > 1)
        <div class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            @if ($categories->count() > 1)
                <div class="flex flex-wrap gap-2">
                    @foreach ($categories as $categoryOption)
                        <button
                            type="button"
                            x-on:click="category = category === @js($categoryOption->value) ? null : @js($categoryOption->value)"
                            x-bind:aria-pressed="category === @js($categoryOption->value)"
                            class="rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-700 transition hover:bg-primary-500/10 aria-pressed:bg-primary-600 aria-pressed:text-white max-sm:py-1.5 dark:bg-white/5 dark:text-gray-300"
                        >{{ $categoryOption->getLabel() }}</button>
                    @endforeach
                </div>
            @endif

            @if ($suppliers->count() > 1)
                <label class="ms-auto inline-flex shrink-0 cursor-pointer items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                    <input type="checkbox" x-model="bySupplier" class="fi-checkbox-input" />
                    Nach Lieferant gruppieren
                </label>
            @endif
        </div>
    @endif
</div>
