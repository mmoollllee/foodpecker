@php
    use App\Enums\QuantityMode;
    use App\Enums\RoundPhase;
    use App\Models\CartItem;
    use App\Services\Money\Money;
    use App\Services\Rounds\WholePackageWish;

    /** @var \App\Models\Round|null $round */
    /** @var \App\Models\Group $group */
    /** @var \App\Services\Estimates\RoundEstimate|null $estimate */
    /** @var \App\Services\Estimates\RoundEstimate|null $nextRoundEstimate */
    /** @var \App\Services\Estimates\RoundEstimate $catalogEstimate */
    $userId = auth()->id();
    $wholePackages = app(WholePackageWish::class);
    $quantityChip = fn (CartItem $item): string => $item->quantity_mode === QuantityMode::Exact
        ? 'bg-sky-500/10 text-sky-700 dark:text-sky-300'
        : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300';
    $showRoundPart = $round && ($items->isNotEmpty() || $canShop);
    $showNextPart = $nextItems->isNotEmpty() || ! $canShop;
@endphp

<x-filament-panels::page>
    @if ($round)
        @if ($participant?->removed)
            <div class="rounded-xl border border-rose-500/30 bg-rose-500/5 p-4 text-sm text-rose-700 dark:text-rose-300">
                Du wurdest aus dieser Bestellung ausgeschlossen: „{{ $participant->remove_reason }}“. Bei Fragen sprich den Lead direkt an.
                Was du in den Warenkorb legst, kommt in die nächste Runde.
            </div>
        @elseif ($round->phase !== RoundPhase::Shopping)
            <div class="rounded-xl border border-gray-200 p-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                Der Einkauf ist vorbei — die Runde ist in der Phase „{{ $round->phase->getLabel() }}“. Deine Wünsche dort lassen sich nicht mehr ändern;
                was du tatsächlich bekommst, steht in den
                <a href="{{ $roundUrl }}?phase=finalizing" class="font-medium text-primary-600 underline dark:text-primary-400">Vorschlägen der Runde</a>.
                Was du jetzt in den Warenkorb legst, kommt in die nächste Runde{{ $round->holdsWishesOf(auth()->user()) ? ' — was schon in dieser Runde liegt, erst wenn die Bestellung steht' : '' }}.
            </div>
        @elseif ($isFull)
            <div class="rounded-xl border border-amber-500/30 bg-amber-500/5 p-4 text-sm text-amber-800 dark:text-amber-200">
                Die Runde ist voll (maximal {{ $round->max_participants }} Teilnehmer). Frag den Lead, ob noch jemand dazukommen kann —
                was du in den Warenkorb legst, kommt so lange in die nächste Runde.
            </div>
        @endif

        @if ($carriedOver > 0)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-500/30 bg-amber-500/5 p-4 text-sm text-amber-800 dark:text-amber-200">
                <p class="min-w-0 flex-1">
                    „{{ $round->title }}“ hat {{ $carriedOver === 1 ? '1 Artikel' : $carriedOver.' Artikel' }} aus deinem Warenkorb übernommen.
                    Passt noch alles?{{ $round->shopping_deadline ? ' Ändern kannst du es bis '.$round->shopping_deadline->format('d.m.Y').'.' : '' }}
                </p>
                <x-foodpecker.action :action="$this->confirmCarriedOverAction" />
            </div>
        @endif
    @endif

    <x-filament::section heading="Dein Warenkorb">
        <x-slot name="description">
            @if ($canShop)
                Alle in der Gruppe sehen, was du in den Korb legst. Was „{{ $round->title }}“ nicht hat, kommt in die nächste Runde.
            @elseif ($round)
                Alle in der Gruppe sehen, was du in den Korb legst. Was du jetzt hineinlegst, kommt in die nächste Runde.
            @else
                Gerade läuft keine Bestellrunde. Was du in den Korb legst, kommt beim Start der nächsten automatisch hinein — alle in der Gruppe sehen es.
            @endif
        </x-slot>

        <x-slot name="afterHeader">
            <x-foodpecker.action :action="$this->addItemAction" />
        </x-slot>

        <div class="space-y-6">
            @if ($showRoundPart)
                <div>
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">
                        In „{{ $round->title }}“
                        <span class="font-normal text-gray-500">· {{ $round->phase === RoundPhase::Shopping ? ($round->shopping_deadline ? 'Einkauf bis '.$round->shopping_deadline->format('d.m.Y') : 'Einkauf läuft') : 'Einkauf vorbei' }}</span>
                    </h3>

                    @if ($items->isEmpty())
                        <p class="mt-2 text-sm text-gray-500">Noch nichts in dieser Runde. Such dir unten etwas aus — exakt oder als flexible Spanne.</p>
                    @else
                        @php
                            // More than one section: a heading per supplier instead of the supplier column, with a subtotal from two items on.
                            $groupsItems = $itemSections->count() > 1;
                            $shareOf = fn (CartItem $item): int => $estimate->forProduct($item->product_id)?->shareCentsFor($userId) ?? 0;
                        @endphp

                        {{-- On phones every item becomes a card: product and price, then amount, note and buttons. --}}
                        <div class="mt-2 sm:overflow-x-auto">
                            <table class="min-w-full text-sm max-sm:block">
                                <thead class="border-b border-gray-200 max-sm:hidden dark:border-white/10">
                                    <tr class="text-left">
                                        <th class="py-2 pr-4 font-semibold">Produkt</th>
                                        @unless ($groupsItems)
                                            <th class="px-3 py-2 font-semibold">Lieferant</th>
                                        @endunless
                                        <th class="px-3 py-2 font-semibold">Menge</th>
                                        <th class="px-3 py-2 text-right font-semibold">Voraussichtlich</th>
                                        <th class="px-3 py-2 font-semibold">Notiz</th>
                                        <th class="px-3 py-2"></th>
                                    </tr>
                                </thead>
                                @foreach ($itemSections as $section)
                                    <tbody class="divide-y divide-gray-100 max-sm:block dark:divide-white/5">
                                        @if ($groupsItems)
                                            @php $subtotal = $section['items']->count() > 1 ? $section['items']->sum($shareOf) : 0; @endphp
                                            <tr class="max-sm:flex max-sm:items-baseline max-sm:justify-between max-sm:gap-3">
                                                <th scope="rowgroup" colspan="2" class="pt-4 pb-1 pr-4 text-left font-semibold text-gray-950 dark:text-white">{{ $section['supplier']?->name ?? 'Ohne Lieferant' }}</th>
                                                <td class="whitespace-nowrap pt-4 pb-1 text-right text-xs tabular-nums text-gray-500 sm:px-3">{{ $subtotal > 0 ? '≈ '.Money::format($subtotal) : '' }}</td>
                                                <td class="max-sm:hidden" colspan="2"></td>
                                            </tr>
                                        @endif
                                        @foreach ($section['items'] as $item)
                                            @php $share = $shareOf($item); @endphp
                                            <tr class="max-sm:flex max-sm:flex-wrap max-sm:items-center max-sm:gap-x-3 max-sm:gap-y-1.5 max-sm:py-3">
                                                <td class="max-sm:basis-full sm:py-2 sm:pr-4">
                                                    <div class="flex items-start justify-between gap-3">
                                                        <div class="min-w-0">
                                                            <div class="font-medium">{{ $item->product?->name }}</div>
                                                            <div class="text-xs text-gray-500">
                                                                @unless ($groupsItems)
                                                                    <span class="sm:hidden">{{ $item->product?->supplier?->name }} ·</span>
                                                                @endunless
                                                                @if ($whole = $wholePackages->describe($round, $item))
                                                                    {{ $whole }}, ungeöffnet
                                                                @else
                                                                    {{ $item->preferredTier?->label ?? $item->product?->packagingSummary() }}
                                                                @endif
                                                            </div>
                                                            @if ($canShop && $item->isCarriedOver())
                                                                <div class="text-xs font-medium text-amber-700 dark:text-amber-300">Im Korb seit {{ $item->created_at?->format('d.m.Y') }} · bitte prüfen</div>
                                                            @endif
                                                        </div>
                                                        <div class="whitespace-nowrap tabular-nums sm:hidden">{{ $share > 0 ? '≈ '.Money::format($share) : '—' }}</div>
                                                    </div>
                                                </td>
                                                @unless ($groupsItems)
                                                    <td class="px-3 py-2 text-gray-600 max-sm:hidden dark:text-gray-300">{{ $item->product?->supplier?->name }}</td>
                                                @endunless
                                                <td class="sm:px-3 sm:py-2">
                                                    <span class="inline-block rounded px-2 py-0.5 text-xs {{ $quantityChip($item) }}">{{ $item->summary() }}</span>
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums max-sm:hidden">{{ $share > 0 ? '≈ '.Money::format($share) : '—' }}</td>
                                                <td class="text-xs italic text-gray-500 max-sm:min-w-0 max-sm:flex-1 max-sm:truncate sm:px-3 sm:py-2">{{ \Illuminate\Support\Str::limit($item->notes ?? '', 40) }}</td>
                                                <td class="whitespace-nowrap text-right max-sm:ms-auto sm:px-3 sm:py-2">
                                                    <div class="flex items-center justify-end gap-3">
                                                        <x-foodpecker.action :action="($this->editItemAction)(['item' => $item->id])" />
                                                        <x-foodpecker.action :action="($this->removeItemAction)(['item' => $item->id])" />
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                @endforeach
                                <tfoot class="border-t border-gray-200 max-sm:block dark:border-white/10">
                                    <tr class="max-sm:flex max-sm:items-start max-sm:gap-3 max-sm:pt-3">
                                        <td class="font-semibold max-sm:min-w-0 max-sm:flex-1 sm:py-2 sm:pr-4" colspan="{{ $groupsItems ? 2 : 3 }}">
                                            Voraussichtlich gesamt
                                            <span class="block text-xs font-normal text-gray-500">inkl. Aufwandsentschädigung und Vereinsbeitrag · der Versand kommt nach den Rückmeldungen der Lieferanten dazu</span>
                                        </td>
                                        <td class="whitespace-nowrap text-right font-semibold tabular-nums sm:px-3 sm:py-2">≈ {{ Money::format($estimate->totalCentsFor($userId)) }}</td>
                                        <td class="max-sm:hidden" colspan="2"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    @endif
                </div>
            @endif

            @if ($showNextPart)
                <div>
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Für die nächste Runde</h3>

                    @if ($nextItems->isEmpty())
                        <p class="mt-2 text-sm text-gray-500">Noch nichts. Such dir unten etwas aus — exakt oder als flexible Spanne.</p>
                    @else
                        @php
                            $groupsNextItems = $nextItemSections->count() > 1;
                            $nextShareOf = fn (CartItem $item): int => $nextRoundEstimate?->forProduct($item->product_id)?->shareCentsFor($userId) ?? 0;
                        @endphp

                        {{-- On phones every item becomes a card, like the round's part above — by supplier, too. --}}
                        <div class="mt-2 sm:overflow-x-auto">
                            <table class="min-w-full text-sm max-sm:block">
                                <thead class="border-b border-gray-200 max-sm:hidden dark:border-white/10">
                                    <tr class="text-left">
                                        <th class="py-2 pr-4 font-semibold">Produkt</th>
                                        <th class="px-3 py-2 font-semibold">Menge</th>
                                        <th @class(['px-3 py-2 font-semibold', 'text-right' => ! $canShop])>{{ $canShop ? 'Warum nicht in dieser Runde' : 'Voraussichtlich' }}</th>
                                        <th class="px-3 py-2"></th>
                                    </tr>
                                </thead>
                                @foreach ($nextItemSections as $section)
                                    <tbody class="divide-y divide-gray-100 max-sm:block dark:divide-white/5">
                                        @if ($groupsNextItems)
                                            @php $subtotal = ! $canShop && $section['items']->count() > 1 ? $section['items']->sum($nextShareOf) : 0; @endphp
                                            <tr class="max-sm:flex max-sm:items-baseline max-sm:justify-between max-sm:gap-3">
                                                <th scope="rowgroup" colspan="2" class="pt-4 pb-1 pr-4 text-left font-semibold text-gray-950 dark:text-white">{{ $section['supplier']?->name ?? 'Ohne Lieferant' }}</th>
                                                <td class="whitespace-nowrap pt-4 pb-1 text-right text-xs tabular-nums text-gray-500 max-sm:empty:hidden sm:px-3">{{ $subtotal > 0 ? '≈ '.Money::format($subtotal) : '' }}</td>
                                                <td class="max-sm:hidden"></td>
                                            </tr>
                                        @endif
                                        @foreach ($section['items'] as $item)
                                            @php
                                                $available = ! in_array((int) $item->product_id, $unavailableIds, true);
                                                $share = $nextShareOf($item);
                                                $whole = $wholePackages->describe($group, $item);
                                            @endphp
                                            <tr class="max-sm:flex max-sm:flex-wrap max-sm:items-center max-sm:gap-x-3 max-sm:gap-y-1.5 max-sm:py-3">
                                                <td class="max-sm:basis-full sm:py-2 sm:pr-4">
                                                    <div class="font-medium">
                                                        {{ $item->product?->name }}
                                                        @unless ($available)
                                                            <span class="text-xs font-normal text-gray-400">(gibt es nicht mehr)</span>
                                                        @endunless
                                                    </div>
                                                    <div class="text-xs text-gray-500">
                                                        {{ collect([$groupsNextItems ? null : $item->product?->supplier?->name, $whole ? $whole.', ungeöffnet' : null, 'im Korb seit '.$item->created_at?->format('d.m.Y')])->filter()->implode(' · ') }}
                                                        @if ($item->returnedFrom)
                                                            · zurück aus „{{ $item->returnedFrom->title }}“
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="sm:px-3 sm:py-2">
                                                    <span class="inline-block rounded px-2 py-0.5 text-xs {{ $quantityChip($item) }}">{{ $item->summary() }}</span>
                                                </td>
                                                @if ($canShop)
                                                    {{-- On phones the reason gets a line of its own below the buttons. --}}
                                                    <td class="text-xs text-gray-500 max-sm:order-last max-sm:basis-full sm:px-3 sm:py-2">{{ $reasons->get($item->id) }}</td>
                                                @else
                                                    <td class="whitespace-nowrap tabular-nums max-sm:min-w-0 max-sm:flex-1 sm:px-3 sm:py-2 sm:text-right">{{ $share > 0 ? '≈ '.Money::format($share) : '—' }}</td>
                                                @endif
                                                <td class="whitespace-nowrap text-right max-sm:ms-auto sm:px-3 sm:py-2">
                                                    <div class="flex items-center justify-end gap-3">
                                                        @if ($available)
                                                            <x-foodpecker.action :action="($this->editItemAction)(['item' => $item->id])" />
                                                        @endif
                                                        <x-foodpecker.action :action="($this->removeItemAction)(['item' => $item->id])" />
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                @endforeach
                                @unless ($canShop)
                                    <tfoot class="border-t border-gray-200 max-sm:block dark:border-white/10">
                                        <tr class="max-sm:flex max-sm:items-start max-sm:gap-3 max-sm:pt-3">
                                            <td class="font-semibold max-sm:min-w-0 max-sm:flex-1 sm:py-2 sm:pr-4" colspan="2">
                                                Voraussichtlich gesamt
                                                <span class="block text-xs font-normal text-gray-500">Warenwert mit den Listenpreisen · Beiträge und Versand kommen mit der Runde dazu</span>
                                            </td>
                                            <td class="whitespace-nowrap text-right font-semibold tabular-nums sm:px-3 sm:py-2">≈ {{ Money::format($nextRoundEstimate->totalCentsFor($userId)) }}</td>
                                            <td class="max-sm:hidden"></td>
                                        </tr>
                                    </tfoot>
                                @endunless
                            </table>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </x-filament::section>

    @if ($suggestions->isNotEmpty())
        <x-filament::section :heading="'Letztes Mal ('.$suggestions->first()['round_title'].') hast du bekommen'">
            <x-slot name="afterHeader">
                <x-foodpecker.action :action="$this->copyPreviousOrderAction" />
            </x-slot>

            <div class="flex flex-wrap gap-2">
                @foreach ($suggestions as $suggestion)
                    <button
                        type="button"
                        wire:click="mountAction('addItem', @js(['product' => $suggestion['product_id'], 'quantity' => $suggestion['quantity']]))"
                        class="rounded-full bg-gray-100 px-3 py-1 text-xs hover:bg-primary-500/10 max-sm:py-1.5 dark:bg-white/5"
                    >
                        + {{ $suggestion['product_name'] }} · {{ CartItem::formatAmount($suggestion['quantity'], $suggestion['unit']) }}
                    </button>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    <x-filament::section :heading="$canShop ? 'Sortiment dieser Runde' : 'Sortiment der Gruppe'">
        <x-slot name="description">
            @if ($canShop)
                Stöbern, vergleichen, in den Korb legen. Die Preise sind geschätzt — je mehr die Gruppe bestellt, desto günstiger wird es oft.
            @else
                Stöbern und für die nächste Runde in den Korb legen. Die Preise sind geschätzt — mit den Listenpreisen und dem, was in den Warenkörben liegt.
            @endif
        </x-slot>

        {{-- The filters stay on the server, so the catalog is filtered there and they end up in the URL. --}}
        <x-foodpecker.catalog-filters
            :categories="$categories"
            :suppliers="$suppliers"
            x-data="{ search: $wire.$entangle('search', true), supplier: $wire.$entangle('supplier', true), category: $wire.$entangle('category', true), bySupplier: $wire.$entangle('bySupplier', true) }"
        />

        @forelse ($catalog as $section)
            @if ($bySupplier)
                <h3 class="mt-8 border-b border-gray-200 pb-2 text-base font-semibold text-gray-950 dark:border-white/10 dark:text-white">{{ $section['supplier']?->name ?? 'Ohne Lieferant' }}</h3>
            @endif

            @foreach ($section['categories'] as $categoryLabel => $products)
                {{-- Below a supplier's heading a category is one level lower. --}}
                <{{ $bySupplier ? 'h4' : 'h3' }} @class([
                    'text-sm font-semibold text-gray-700 dark:text-gray-200',
                    'mt-6' => ! $bySupplier,
                    'mt-4' => $bySupplier,
                ])>{{ $categoryLabel }}</{{ $bySupplier ? 'h4' : 'h3' }}>

                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($products as $product)
                        @php
                            $productEstimate = $catalogEstimate->forProduct($product->id);
                            $wishes = $demand->get($product->id, collect());
                            $wanted = $wishes->isNotEmpty()
                                ? 'Gruppe: '.CartItem::formatRange($wishes->sum(fn (CartItem $item): float => $item->effectiveMin()), $wishes->sum(fn (CartItem $item): float => $item->effectiveMax()), $product->unitLabel())
                                : null;
                            $mine = $myItems->get($product->id);
                        @endphp

                        <x-foodpecker.catalog-product
                            :product="$product"
                            :estimate="$productEstimate"
                            :demand="$wanted"
                            :selected="(bool) $mine"
                            wire:key="product-{{ $product->id }}"
                        >
                            @if ($productEstimate && $productEstimate->freeQuantity() > 0.001)
                                <div class="mt-0.5 text-xs font-medium text-amber-700 dark:text-amber-300">
                                    Noch {{ CartItem::formatAmount($productEstimate->freeQuantity(), $product->unitLabel()) }} frei im Gebinde{{ $canShop ? ' — sie sind ohnehin bestellt.' : '.' }}
                                </div>
                            @endif

                            <x-slot name="footer">
                                @if ($mine)
                                    {{-- Every product is only once in the cart: changed where it is, if it can still change. --}}
                                    <span class="rounded bg-primary-500/10 px-2 py-0.5 text-xs font-medium text-primary-700 dark:text-primary-300">
                                        {{ match (true) {
                                            $mine->isForNextRound() && $canShop => 'Für die nächste Runde',
                                            $mine->isForNextRound() || $canShop => 'Im Korb',
                                            default => 'In „'.$round->title.'“',
                                        } }}: {{ $mine->summary() }}
                                    </span>
                                    @if ($mine->isForNextRound() || $canShop)
                                        <x-filament::button size="xs" color="gray" wire:click="mountAction('editItem', { item: {{ $mine->id }} })">Ändern</x-filament::button>
                                    @endif
                                @else
                                    <span></span>
                                    <x-filament::button size="xs" icon="heroicon-m-plus" wire:click="mountAction('addItem', { product: {{ $product->id }} })">Hinzufügen</x-filament::button>
                                @endif
                            </x-slot>
                        </x-foodpecker.catalog-product>
                    @endforeach
                </div>
            @endforeach
        @empty
            <p class="mt-4 text-sm text-gray-500">Keine Produkte gefunden.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
