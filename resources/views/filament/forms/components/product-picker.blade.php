@php
    use Illuminate\Support\Js;

    /** @var \App\Filament\Forms\Components\ProductPicker $field */
    $catalog = $getCatalog();
    $filterIndex = $getFilterIndex();
    $disabled = $isDisabled();
    $bySupplier = $isGroupedBySupplier();
    $showProduct = $getAction('showProduct');
    $ids = fn ($products): array => $products->map(fn ($product): string => (string) $product->id)->values()->all();
@endphp

<x-dynamic-component
    :component="$getFieldWrapperView()"
    :field="$field"
    label-tag="div"
>
    {{-- The catalog of the cart, with a checkbox per product instead of the cart buttons. Search and filters only hide tiles; the grouping by supplier renders the catalog again. --}}
    <div
        x-data="{
            state: $wire.$entangle(@js($getStatePath())),
            search: '',
            supplier: '',
            category: null,
            bySupplier: @js($bySupplier),
            products: @js((object) $filterIndex),
            init() {
                if (! Array.isArray(this.state)) {
                    this.state = []
                }

                this.$watch('bySupplier', (bySupplier) => $wire.callSchemaComponentMethod(@js($getKey()), 'groupBySupplier', { bySupplier }))
            },
            isShown(id) {
                const product = this.products[id]
                const search = this.search.trim().toLowerCase()

                return (search === '' || product.text.includes(search))
                    && (this.category === null || product.category === this.category)
                    && (! this.supplier || product.supplier === String(this.supplier))
            },
            shownIds(ids = Object.keys(this.products)) {
                return ids.filter((id) => this.isShown(id))
            },
            isFiltered() {
                return this.search.trim() !== '' || this.category !== null || !! this.supplier
            },
            countSelected(ids) {
                const selected = this.state.map(String)

                return ids.filter((id) => selected.includes(id)).length
            },
            areAllShownSelected(ids = undefined) {
                const selected = this.state.map(String)

                return this.shownIds(ids).every((id) => selected.includes(id))
            },
            toggleShown(ids = undefined) {
                const shown = this.shownIds(ids)
                const selected = this.state.map(String)

                this.state = this.areAllShownSelected(ids)
                    ? selected.filter((id) => ! shown.includes(id))
                    : [...new Set([...selected, ...shown])]
            },
        }"
        {{ $getExtraAttributeBag() }}
    >
        @if ($catalog->isEmpty())
            <p class="text-sm text-gray-500">Die Gruppe sieht noch keine Produkte.</p>
        @else
            <x-foodpecker.catalog-filters :categories="$getCategories()" :suppliers="$getSuppliers()" />

            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm">
                <span
                    class="text-gray-600 dark:text-gray-300"
                    x-text="state.length === 0 ? 'Nichts ausgewählt — bestellbar ist alles, was die Gruppe sieht.' : state.length + ' von {{ count($filterIndex) }} Produkten ausgewählt'"
                ></span>

                @unless ($disabled)
                    <x-filament::link tag="button" size="sm" x-show="shownIds().length" x-on:click="toggleShown()">
                        <span x-text="areAllShownSelected() ? (isFiltered() ? 'Angezeigte abwählen' : 'Alle abwählen') : (isFiltered() ? 'Angezeigte auswählen' : 'Alle auswählen')"></span>
                    </x-filament::link>
                @endunless
            </div>

            @foreach ($catalog as $section)
                @php $sectionIds = $ids($section['categories']->flatten(1)); @endphp

                <div x-show="shownIds(@js($sectionIds)).length" wire:key="{{ $getLivewireKey() }}.sections.{{ $bySupplier ? ($section['supplier']?->id ?? 'none') : 'all' }}">
                    @if ($bySupplier)
                        <div class="mt-8 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-gray-200 pb-2 dark:border-white/10">
                            <div class="min-w-0">
                                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $section['supplier']?->name ?? 'Ohne Lieferant' }}</h3>
                                @if (filled($supplierDescription = $getSupplierDescription($section['supplier']?->id)))
                                    <p class="text-xs text-gray-500">{{ $supplierDescription }}</p>
                                @endif
                            </div>

                            <div class="flex items-center gap-3 text-xs">
                                <span class="text-gray-500" x-text="countSelected(@js($sectionIds)) + ' von {{ count($sectionIds) }} ausgewählt'"></span>

                                @unless ($disabled)
                                    <x-filament::link tag="button" size="xs" x-on:click="toggleShown({{ Js::from($sectionIds) }})">
                                        <span x-text="areAllShownSelected(@js($sectionIds)) ? (isFiltered() ? 'Angezeigte abwählen' : 'Alle abwählen') : (isFiltered() ? 'Angezeigte auswählen' : 'Alle auswählen')"></span>
                                    </x-filament::link>
                                @endunless
                            </div>
                        </div>
                    @endif

                    @foreach ($section['categories'] as $categoryLabel => $products)
                        <div x-show="shownIds(@js($ids($products))).length">
                            {{-- Below a supplier's heading a category is one level lower. --}}
                            <{{ $bySupplier ? 'h4' : 'h3' }} @class([
                                'text-sm font-semibold text-gray-700 dark:text-gray-200',
                                'mt-6' => ! $bySupplier,
                                'mt-4' => $bySupplier,
                            ])>{{ $categoryLabel }}</{{ $bySupplier ? 'h4' : 'h3' }}>

                            <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                @foreach ($products as $product)
                                    <x-foodpecker.catalog-product
                                        as="label"
                                        :product="$product"
                                        :demand="$getDescription($product->id)"
                                        x-show="isShown('{{ $product->id }}')"
                                        wire:key="{{ $getLivewireKey() }}.products.{{ $product->id }}"
                                        class="cursor-pointer has-checked:border-primary-500/50 has-checked:bg-primary-500/5"
                                    >
                                        <x-slot name="footer">
                                            {{ $showProduct(['product' => $product->id]) }}
                                            <span class="flex items-center gap-2 text-xs font-medium text-gray-600 dark:text-gray-300">
                                                Im Sortiment
                                                <input type="checkbox" value="{{ $product->id }}" x-model="state" class="fi-checkbox-input" @disabled($disabled) />
                                            </span>
                                        </x-slot>
                                    </x-foodpecker.catalog-product>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach

            <p x-cloak x-show="! shownIds().length" class="mt-4 text-sm text-gray-500">Keine Produkte gefunden.</p>
        @endif
    </div>
</x-dynamic-component>
