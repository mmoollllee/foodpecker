@php
    use App\Enums\QuantityMode;
    use App\Models\CartItem;
    use App\Models\RoundParticipant;
    use App\Services\Money\Money;
    use App\Services\Rounds\WholePackageWish;

    /** @var \App\Models\Round $round */
    $currentUserId = $this->currentUser()->id;
    $excludedIds = $round->participants->where('removed', true)->pluck('user_id')->map(fn ($userId): int => (int) $userId)->all();

    // One column per person taking part: you first — even before your first order — then everybody else.
    $columns = $round->participants
        ->where('removed', false)
        ->sortBy(fn ($participant) => [(int) $participant->user_id !== $currentUserId, $participant->user?->first_name])
        ->values();

    if (! $columns->contains(fn ($participant): bool => (int) $participant->user_id === $currentUserId) && $this->canEditCartOf($this->currentUser())) {
        $columns->prepend((new RoundParticipant(['user_id' => $currentUserId]))->setRelation('user', $this->currentUser()));
    }
    $canEdit = $columns->mapWithKeys(fn ($participant): array => [(int) $participant->user_id => $this->canEditCartOf($participant->user)]);

    $itemsByProduct = $round->cartItems
        ->reject(fn (CartItem $item): bool => in_array((int) $item->user_id, $excludedIds, true))
        ->groupBy('product_id')
        ->sortBy(fn ($items) => $items->first()->product?->name);

    $chip = fn (CartItem $item): string => $item->quantity_mode === QuantityMode::Exact
        ? 'bg-sky-500/10 text-sky-700 dark:text-sky-300'
        : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300';
    // Phones show cards where nothing sticks.
    $stickyCell = 'sticky left-0 z-10 max-sm:static sm:bg-white sm:dark:bg-gray-900';
    $estimate = $this->cartEstimate();
    $wholePackages = app(WholePackageWish::class);
@endphp

@if ($itemsByProduct->isEmpty())
    <p class="mt-4 text-sm text-gray-500">Noch nichts in den Warenkörben.</p>
@elseif ($columns->isNotEmpty())
    {{-- On phones the table turns into one card per product: the product and the group's amount, your wish, then everybody else's. --}}
    <div class="mt-4 sm:overflow-x-auto">
        <table class="w-full text-sm max-sm:block">
            <thead class="border-b border-gray-200 max-sm:hidden dark:border-white/10">
                <tr class="text-left">
                    <th class="{{ $stickyCell }} min-w-48 py-2 pe-4 font-semibold">Produkt</th>
                    <th class="px-3 py-2 text-end font-semibold">Summe</th>
                    @foreach ($columns as $participant)
                        @php $isMe = (int) $participant->user_id === $currentUserId; @endphp
                        <th @class(['px-3 py-2 text-center font-semibold', 'bg-primary-500/5' => $isMe]) title="{{ $participant->user?->fullName() }}">
                            {{ $participant->user?->first_name ?? '—' }}
                            @if ($isMe)
                                <span class="block text-xs font-normal text-gray-500">du</span>
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 max-sm:block dark:divide-white/5">
                @foreach ($itemsByProduct as $productId => $items)
                    @php
                        $product = $items->first()->product;
                        $unit = $product?->unitLabel();
                        $min = $items->sum(fn (CartItem $item): float => $item->effectiveMin());
                        $max = $items->sum(fn (CartItem $item): float => $item->effectiveMax());
                    @endphp
                    <tr class="align-top max-sm:flex max-sm:flex-wrap max-sm:gap-x-3 max-sm:gap-y-2 max-sm:py-3">
                        <td class="{{ $stickyCell }} pe-4 max-sm:min-w-0 max-sm:flex-1 max-sm:pe-0 sm:py-2">
                            <div class="font-medium">
                                {{ $product?->name }}
                                @if ($product?->trashed())
                                    <span class="text-xs text-gray-400">(archiviert)</span>
                                @endif
                            </div>
                            <div class="text-xs text-gray-500">{{ $product?->supplier?->name }} · {{ $product?->packagingSummary() }}</div>
                            @if ($productEstimate = $estimate->forProduct((int) $productId))
                                <div class="text-xs text-gray-500">
                                    ≈ {{ $productEstimate->distribution->mix->describe() }}
                                    @if ($productEstimate->freeQuantity() > 0.001)
                                        · <span class="text-amber-700 dark:text-amber-300">noch {{ CartItem::formatAmount($productEstimate->freeQuantity(), $unit) }} frei</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td class="whitespace-nowrap text-end tabular-nums sm:px-3 sm:py-2">
                            {{ CartItem::formatRange($min, $max, $unit) }}
                            @if ($productEstimate)
                                <div class="text-xs text-gray-500">≈ {{ Money::format($productEstimate->distribution->totalPriceCents()) }}</div>
                            @endif
                        </td>
                        @foreach ($columns as $participant)
                            @php
                                $userId = (int) $participant->user_id;
                                $isMe = $userId === $currentUserId;
                                $item = $items->first(fn (CartItem $item): bool => (int) $item->user_id === $userId);
                                $whole = $item ? $wholePackages->describe($round, $item) : null;
                                $tooltip = collect([
                                    $whole ? $whole.', ungeöffnet' : null,
                                    $item?->exact_only && ! $whole ? 'Genau diese Menge' : null,
                                    $item?->notes ? '„'.$item->notes.'“' : null,
                                    $item?->isCarriedOver() ? 'Aus dem Warenkorb übernommen (seit '.$item->created_at?->format('d.m.Y').' darin), noch nicht geprüft' : null,
                                ])->filter()->implode(' · ') ?: null;
                            @endphp
                            <td @class([
                                'whitespace-nowrap text-center sm:px-3 sm:py-2',
                                'bg-primary-500/5 max-sm:flex max-sm:basis-full max-sm:items-center max-sm:justify-between max-sm:gap-3 max-sm:rounded-lg max-sm:px-3 max-sm:py-1.5' => $isMe,
                                // The lead adds for others with „Produkt hinzufügen“ below.
                                'max-sm:hidden' => ! $isMe && ! $item,
                            ])>
                                <span class="max-sm:inline-flex max-sm:items-center max-sm:gap-1.5">
                                    <span class="text-xs font-medium sm:hidden">{{ $isMe ? 'Du' : $participant->user?->first_name }}</span>
                                    @if ($canEdit[$userId] ?? false)
                                        <button
                                            type="button"
                                            wire:click="mountAction('editCartItem', @js(['product' => (int) $productId, 'user' => $userId]))"
                                            @if ($tooltip) x-tooltip="{ content: @js($tooltip), theme: $store.theme }" @endif
                                            @class([
                                                'rounded px-2 py-0.5 text-xs transition hover:ring-2 hover:ring-primary-500/50 max-sm:py-1',
                                                $item ? $chip($item) : 'text-gray-400 hover:text-primary-600 max-sm:bg-gray-100 max-sm:dark:bg-white/5',
                                                'ring-1 ring-amber-500/60' => $item?->isCarriedOver(),
                                            ])
                                            aria-label="{{ $item ? 'Menge von '.$participant->user?->first_name.' ändern' : $product?->name.' für '.$participant->user?->first_name.' hinzufügen' }}"
                                        >{{ $item ? $item->summary() : '+' }}</button>
                                    @elseif ($item)
                                        <span
                                            @if ($tooltip) x-tooltip="{ content: @js($tooltip), theme: $store.theme }" @endif
                                            @class(['inline-block rounded px-2 py-0.5 text-xs', $chip($item), 'ring-1 ring-amber-500/60' => $item->isCarriedOver()])
                                        >{{ $item->summary() }}</span>
                                    @else
                                        <span class="text-gray-300 dark:text-gray-600">—</span>
                                    @endif
                                </span>
                                @if ($item && ($share = $productEstimate?->shareCentsFor($userId)))
                                    <div @class(['mt-0.5 text-xs tabular-nums text-gray-500 max-sm:mt-0', 'max-sm:hidden' => ! $isMe])>≈ {{ Money::format($share) }}</div>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-gray-200 max-sm:block dark:border-white/10">
                <tr class="text-sm font-semibold max-sm:flex max-sm:flex-wrap max-sm:justify-between max-sm:gap-x-3 max-sm:gap-y-2 max-sm:pt-3">
                    <th class="{{ $stickyCell }} text-left sm:py-2 sm:pe-4">
                        Voraussichtlich
                        <span class="block text-xs font-normal text-gray-500">inkl. Beiträge, ohne Versand</span>
                    </th>
                    <td class="whitespace-nowrap text-end tabular-nums sm:px-3 sm:py-2">{{ Money::format($estimate->withFees($estimate->goodsCents())) }}</td>
                    @foreach ($columns as $participant)
                        @php
                            $isMe = (int) $participant->user_id === $currentUserId;
                            $total = $estimate->totalCentsFor((int) $participant->user_id);
                        @endphp
                        <td @class([
                            'whitespace-nowrap px-3 text-center tabular-nums sm:py-2',
                            'bg-primary-500/5 max-sm:flex max-sm:basis-full max-sm:justify-between max-sm:rounded-lg max-sm:py-1.5' => $isMe,
                            'max-sm:hidden' => ! $isMe || $total <= 0,
                        ])>
                            <span class="sm:hidden">Du zahlst etwa</span>
                            {{ $total > 0 ? Money::format($total) : '—' }}
                        </td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>
@endif

<div class="mt-3 [&:not(:has(*))]:hidden">
    <x-foodpecker.action :action="$this->addCartItemAction" />
</div>

@if ($excludedIds !== [])
    <p class="mt-3 text-xs text-gray-500">Warenkörbe ausgeschlossener Teilnehmer zählen nicht mehr.</p>
@endif
