@php
    use App\Enums\SupplierMailType;
    use App\Services\Money\Money;

    /** @var \App\Models\Supplier $supplier */
    /** @var \App\Models\RoundSupplier|null $record */
    $editable = $this->canRecordSupplierFeedback();
    $packagesByProduct = $this->feedbackPackages($supplier);
    $relevantTierIds = $this->relevantFeedbackTierIds();
    $hiddenCount = $packagesByProduct->sum(function ($tiers) use ($relevantTierIds): int {
        $shown = $tiers->filter(fn ($tier) => in_array($tier->id, $relevantTierIds, true));

        return $shown->isEmpty() ? 0 : $tiers->count() - $shown->count();
    });
    $account = $supplier->accountFor($this->getRound()->group);
    $confirmed = $this->getRound()->packagePrices()->get()->keyBy('price_tier_id');
    $hasResponded = (bool) $record?->hasResponded();
    $wasAsked = $record?->inquired_at !== null;
@endphp

<section class="rounded-xl border border-gray-200 p-4 dark:border-white/10" wire:key="supplier-{{ $supplier->id }}" aria-label="{{ $supplier->name }}" x-data="{ allPackages: false }">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
            <div class="font-medium">{{ $supplier->name }}</div>
            @if ($account?->customer_number || $account?->self_pickup)
                <div class="text-xs text-gray-500">
                    {{ collect([$account->customer_number ? 'Kundennr. '.$account->customer_number : null, $account->self_pickup ? 'wir holen ab' : null])->filter()->implode(' · ') }}
                </div>
            @endif
            <div class="mt-1 text-xs">
                @if ($hasResponded)
                    <span class="rounded-full bg-emerald-500/10 px-2 py-0.5 font-medium text-emerald-700 dark:text-emerald-300">✓ Rückmeldung {{ $record->responded_at->format('d.m.') }}</span>
                @elseif ($wasAsked)
                    <span class="rounded-full bg-amber-500/10 px-2 py-0.5 font-medium text-amber-700 dark:text-amber-300">angefragt {{ $record->inquired_at->format('d.m.') }} · wartet auf Antwort</span>
                @else
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 font-medium text-gray-600 dark:bg-white/5 dark:text-gray-300">noch nicht angefragt</span>
                @endif
            </div>
        </div>

        @if ($editable)
            <div class="flex flex-wrap items-center gap-2">
                @unless ($hasResponded)
                    <x-filament::button size="xs" :color="$wasAsked ? 'gray' : 'primary'" icon="heroicon-o-envelope" wire:click="openSupplierMail({{ $supplier->id }}, '{{ SupplierMailType::PriceInquiry->value }}')">
                        {{ $wasAsked ? 'Anfrage erneut öffnen' : 'Anfrage öffnen' }}
                    </x-filament::button>
                @endunless
                @if ($wasAsked && ! $hasResponded)
                    <x-filament::button size="xs" color="gray" icon="heroicon-o-arrow-uturn-right" wire:click="openSupplierMail({{ $supplier->id }}, '{{ SupplierMailType::FollowUp->value }}')">
                        Nachfassen
                    </x-filament::button>
                @endif
                <x-foodpecker.action :action="($this->composeSupplierMailAction)(['type' => SupplierMailType::PriceInquiry->value, 'supplier' => $supplier->id, 'label' => 'Text anpassen'])" />
            </div>
        @endif
    </div>

    <div class="mt-3 space-y-3">
        @foreach ($packagesByProduct as $productId => $tiers)
            @php
                $shownTierIds = $tiers->filter(fn ($tier) => in_array($tier->id, $relevantTierIds, true))->pluck('id')->all();
            @endphp
            <div>
                <div class="text-sm font-medium">
                    {{ $tiers->first()->product?->name }}
                    <span class="font-normal text-gray-500">· gewünscht {{ $this->wantedQuantity((int) $productId) }}</span>
                </div>

                <div class="mt-1 divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($tiers as $tier)
                        @php
                            $price = $confirmed->get($tier->id);
                            $hidden = $shownTierIds !== [] && ! in_array($tier->id, $shownTierIds, true);
                            $difference = $price?->price_cents !== null && $tier->price_cents > 0 ? ($price->price_cents - $tier->price_cents) / $tier->price_cents * 100 : null;
                        @endphp
                        <div class="flex flex-wrap items-center justify-between gap-2 py-1.5 text-sm" @if ($hidden) x-show="allPackages" x-cloak @endif>
                            <div class="min-w-0">
                                {{ $tier->label }}
                                @if ($tier->belongsToGroup())
                                    <span class="rounded bg-primary-500/10 px-1.5 py-0.5 text-xs text-primary-700 dark:text-primary-300">eure Absprache</span>
                                @endif
                                @if ($tier->article_number)
                                    <span class="text-xs text-gray-500">Art.-Nr. {{ $tier->article_number }}</span>
                                @endif
                                <div class="text-xs text-gray-500">
                                    Liste {{ $tier->formattedPrice() }}
                                    @if ($difference !== null && abs($difference) >= 0.5)
                                        <span @class(['font-medium', 'text-rose-600 dark:text-rose-400' => $difference > 0, 'text-emerald-600 dark:text-emerald-400' => $difference < 0])>
                                            · {{ $difference > 0 ? '+' : '−' }}{{ number_format(abs($difference), 0, ',', '.') }} %
                                        </span>
                                    @endif
                                    @if ($price && ! $price->is_available)
                                        <span class="font-medium text-rose-600 dark:text-rose-400">· nicht lieferbar</span>
                                    @endif
                                </div>
                            </div>

                            @if ($editable)
                                <div class="flex items-center gap-3">
                                    <label class="flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-400">
                                        <x-filament::input.checkbox wire:model="supplierFeedback.{{ $supplier->id }}.unavailable.{{ $tier->id }}" />
                                        nicht lieferbar
                                    </label>
                                    <x-filament::input.wrapper suffix="€" class="w-32">
                                        <x-filament::input
                                            type="text"
                                            inputmode="decimal"
                                            wire:model="supplierFeedback.{{ $supplier->id }}.prices.{{ $tier->id }}"
                                            :placeholder="Money::toInputString($tier->price_cents)"
                                            :aria-label="'Bestätigter Preis für '.$tier->label"
                                        />
                                    </x-filament::input.wrapper>
                                </div>
                            @else
                                <div class="text-sm tabular-nums">{{ Money::format($price?->price_cents ?? $tier->price_cents) }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    @if ($hiddenCount > 0)
        <button type="button" class="mt-2 text-xs text-primary-600 hover:underline dark:text-primary-400" x-on:click="allPackages = ! allPackages">
            <span x-show="! allPackages">Alle Gebinde zeigen (+{{ $hiddenCount }})</span>
            <span x-show="allPackages" x-cloak>Nur Gebinde aus dem Vorschlag zeigen</span>
        </button>
    @endif

    <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-3 dark:border-white/5">
        @if ($editable)
            <div class="space-y-2">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                    <span class="w-20">Versand</span>
                    <x-filament::input.wrapper suffix="€" class="w-32 shrink-0">
                        <x-filament::input
                            type="text"
                            inputmode="decimal"
                            wire:model="supplierFeedback.{{ $supplier->id }}.shipping"
                            placeholder="0,00"
                            aria-label="Versandkosten"
                        />
                    </x-filament::input.wrapper>
                    <span class="text-xs text-gray-500">wird anteilig zum Warenwert verteilt</span>
                </div>
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                    <span class="w-20">Gutschrift</span>
                    <x-filament::input.wrapper suffix="€" class="w-32 shrink-0">
                        <x-filament::input
                            type="text"
                            inputmode="decimal"
                            wire:model="supplierFeedback.{{ $supplier->id }}.credit"
                            placeholder="0,00"
                            aria-label="Gutschrift"
                        />
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper class="w-48 shrink-0">
                        <x-filament::input
                            type="text"
                            wire:model="supplierFeedback.{{ $supplier->id }}.credit_note"
                            placeholder="wofür, z. B. Pfandeimer"
                            aria-label="Wofür die Gutschrift ist"
                        />
                    </x-filament::input.wrapper>
                </div>
            </div>
            <x-filament::button size="sm" wire:click="saveSupplierFeedback({{ $supplier->id }})">
                Rückmeldung speichern
            </x-filament::button>
        @else
            <div class="text-sm text-gray-600 dark:text-gray-400">
                Versand: {{ $record?->shipping_cents !== null ? Money::format($record->shipping_cents) : 'noch offen' }}
                @if ($record?->credit_cents)
                    · Gutschrift − {{ Money::format($record->credit_cents) }}{{ $record->credit_note ? ' ('.$record->credit_note.')' : '' }}
                @endif
            </div>
        @endif
    </div>
</section>
