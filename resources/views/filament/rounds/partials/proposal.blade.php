@php
    use App\Enums\ProposalStatus;
    use App\Enums\VoteValue;
    use App\Models\CartItem;
    use App\Services\Money\Money;
    use App\Services\Proposals\ProposalWorkflow;

    /** @var \App\Models\OrderProposal $proposal */
    $round = $this->getRound();
    $currentUserId = $this->currentUser()->id;
    $consensus = $this->consensusFor($proposal);
    $totals = $this->totalsFor($proposal);
    $shares = collect($totals->perParticipant)->keyBy('userId');
    $isVotedOn = in_array($proposal->status, [ProposalStatus::Published, ProposalStatus::Chosen], true);
    $canVoteHere = $proposal->isPublished() && $this->currentUser()->can('vote', $round);
    $stakeholderIds = $proposal->items->flatMap(fn ($item) => $item->stakeholderIds())->unique();

    // One column per person: you first, then everybody else who takes part or gets something.
    $columns = $round->participants
        ->filter(fn ($participant) => ! $participant->removed || $stakeholderIds->contains((int) $participant->user_id))
        ->sortBy(fn ($participant) => [(int) $participant->user_id !== $currentUserId, $participant->user?->first_name])
        ->values();

    $firstNames = $columns->mapWithKeys(fn ($participant): array => [(int) $participant->user_id => $participant->user?->first_name ?? '—']);

    $percent = fn ($value): string => number_format((float) $value, 1, ',', '.').' %';
    $costRows = [
        'Waren' => [$totals->goodsCents, fn ($share) => $share->goodsCents],
        'Versand (anteilig pro Lieferant)' => [$totals->shippingCents, fn ($share) => $share->shippingShareCents],
        ...($totals->creditCents > 0 ? ['Gutschrift (anteilig pro Lieferant)' => [-$totals->creditCents, fn ($share) => -$share->creditShareCents]] : []),
        'Aufwandsentschädigung Lead ('.$percent($round->lead_fee_percent).')' => [$totals->leadFeeCents, fn ($share) => $share->leadFeeCents],
        'Vereinsbeitrag ('.$percent($round->platform_fee_percent).')' => [$totals->platformFeeCents, fn ($share) => $share->platformFeeCents],
    ];
    $proposalTitles = $round->proposals->pluck('title', 'id');
    $adjustable = $proposal->isDraft() && $round->phase === \App\Enums\RoundPhase::Negotiating;

    // Phones show cards where nothing sticks.
    $stickyCell = 'sticky left-0 z-10 max-sm:static sm:bg-white sm:dark:bg-gray-900';
@endphp

<x-filament::section
    :heading="$proposal->title"
    :description="'Vorgeschlagen von '.($proposal->proposedBy?->fullName() ?? '—').($proposal->published_at ? ' · freigegeben '.$proposal->published_at->diffForHumans() : '')"
    collapsible
    persist-collapsed
    :collapse-id="'proposal-'.$proposal->id"
>
    <x-slot name="afterHeader">
        <div class="flex items-center gap-3">
            <x-filament::badge :color="$proposal->status->getColor()">{{ $proposal->status->getLabel() }}</x-filament::badge>
            <span class="text-sm font-semibold tabular-nums">{{ Money::format($totals->grandTotalCents) }}</span>
        </div>
    </x-slot>

    <div class="space-y-4">
        @if ($proposal->description)
            <p class="whitespace-pre-line text-sm text-gray-600 dark:text-gray-400">{{ $proposal->description }}</p>
        @endif

        @if ($proposal->status === ProposalStatus::Chosen)
            <div class="rounded-lg bg-emerald-500/10 px-3 py-2 text-sm text-emerald-700 dark:text-emerald-300">✅ Das ist die finale Bestellung — alle Beteiligten haben zugestimmt.</div>
        @elseif ($proposal->isPublished())
            @if ($consensus->isUnanimous())
                <div class="rounded-lg bg-emerald-500/10 px-3 py-2 text-sm text-emerald-700 dark:text-emerald-300">✅ Einstimmig — alle Beteiligten haben zugestimmt.</div>
            @else
                <div class="rounded-lg bg-amber-500/10 px-3 py-2 text-sm text-amber-800 dark:text-amber-200">
                    {{ app(ProposalWorkflow::class)->explainMissingConsensus($consensus) }}
                </div>
            @endif
        @else
            <p class="text-sm text-gray-500">Entwurf — wird noch vorbereitet. Abgestimmt wird, sobald er freigegeben ist.</p>
        @endif

        @include('filament.rounds.partials.proposal-changes', ['proposal' => $proposal])

        <div class="flex flex-wrap items-center gap-2 [&:not(:has(*))]:hidden">
            <x-foodpecker.action :action="($this->approveAllAction)(['proposal' => $proposal->id])" />
            <x-foodpecker.action :action="($this->chooseProposalAction)(['proposal' => $proposal->id])" />
            <x-foodpecker.action :action="($this->newProposalVersionAction)(['proposal' => $proposal->id])" />
            <x-foodpecker.action :action="($this->withdrawProposalAction)(['proposal' => $proposal->id])" />
        </div>

        {{-- On phones the table turns into one card per position: what it is and costs, your share with the thumbs, then everybody else's. --}}
        <div class="sm:overflow-x-auto">
            <table class="w-full text-sm max-sm:block">
                <thead class="border-b border-gray-200 max-sm:hidden dark:border-white/10">
                    <tr class="text-left">
                        <th class="{{ $stickyCell }} min-w-48 py-2 pe-4 font-semibold">Position</th>
                        <th class="px-3 py-2 text-end font-semibold">Gesamt</th>
                        @foreach ($columns as $participant)
                            @php $isMe = (int) $participant->user_id === $currentUserId; @endphp
                            <th @class(['px-3 py-2 text-center font-semibold', 'bg-primary-500/5' => $isMe]) title="{{ $participant->user?->fullName() }}">
                                <span @class(['line-through text-gray-400' => $participant->removed])>{{ $participant->user?->first_name ?? '—' }}</span>
                                @if ($isMe)
                                    <span class="block text-xs font-normal text-gray-500">du</span>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-100 max-sm:block dark:divide-white/5">
                    @foreach ($proposal->items as $item)
                        @php
                            $itemConsensus = $consensus->forItem($item->id);
                            $unit = $item->product?->unitLabel();
                            $leftover = $item->overhang();
                            $decides = $item->stakeholderIds();
                        @endphp
                        <tr class="align-top max-sm:flex max-sm:flex-wrap max-sm:gap-x-3 max-sm:gap-y-2 max-sm:py-3">
                            <td class="{{ $stickyCell }} pe-4 max-sm:min-w-0 max-sm:flex-1 max-sm:pe-0 sm:py-2">
                                <div @class(['font-medium', 'text-gray-500 line-through' => $item->isDropped()])>{{ $item->product?->name }}</div>
                                <div class="text-xs text-gray-500">{{ $item->isDropped() ? 'gestrichen — wird nicht bestellt' : $item->describePackages() }}</div>
                                @if ($item->notes)
                                    <div class="mt-1 whitespace-pre-line text-xs text-amber-700 dark:text-amber-300">⚠️ {{ $item->notes }}</div>
                                @elseif ($leftover > 0.001)
                                    <div class="mt-1 text-xs text-amber-700 dark:text-amber-300">⚠️ {{ CartItem::formatAmount($leftover, $unit) }} {{ abs($leftover - 1) < 0.0005 ? 'bleibt' : 'bleiben' }} übrig</div>
                                @endif
                                {{-- Phones have no hover for the tooltips, so the reasons are spelled out. --}}
                                @if ($isVotedOn && ($itemConsensus?->rejectedBy ?? []) !== [])
                                    <ul class="mt-1 space-y-0.5 text-xs text-rose-700 sm:hidden dark:text-rose-300">
                                        @foreach ($itemConsensus->rejectedBy as $userId => $reason)
                                            <li>👎 {{ (int) $userId === $currentUserId ? 'Du' : $firstNames->get((int) $userId, '—') }}: „{{ $reason ?? '—' }}“</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-end tabular-nums sm:px-3 sm:py-2">
                                <div>{{ CartItem::formatAmount($item->totalQuantity(), $unit) }}</div>
                                <div class="text-xs text-gray-500">{{ Money::format((int) $item->total_price_cents) }}</div>
                            </td>
                            @foreach ($columns as $participant)
                                @php
                                    $userId = (int) $participant->user_id;
                                    $isMe = $userId === $currentUserId;
                                    $allocation = $item->allocations->first(fn ($allocation) => (int) $allocation->user_id === $userId);
                                    $symbol = match (true) {
                                        ! $isVotedOn => '',
                                        in_array($userId, $itemConsensus?->approvedBy ?? [], true) => '👍',
                                        array_key_exists($userId, $itemConsensus?->rejectedBy ?? []) => '👎',
                                        $proposal->isPublished() => '⏳',
                                        default => '',
                                    };
                                    $vote = $item->votes->firstWhere('user_id', $userId);
                                    $name = $participant->user?->first_name;
                                    $carriedFrom = $itemConsensus?->carriedOverFrom[$userId] ?? null;
                                    $carried = $carriedFrom !== null ? ' (gleiche Menge wie in „'.($proposalTitles->get($carriedFrom) ?? 'anderem Vorschlag').'“)' : '';
                                    $tooltip = match ($symbol) {
                                        '👍' => $name.' stimmt zu'.$carried,
                                        '👎' => $name.': „'.($itemConsensus?->rejectedBy[$userId] ?? $vote?->reason ?? '—').'“'.$carried,
                                        '⏳' => $name.' hat noch nicht abgestimmt',
                                        default => null,
                                    };
                                    $opinion = $allocation ? null : $vote;
                                @endphp
                                <td @class([
                                    'whitespace-nowrap text-center sm:px-3 sm:py-2',
                                    'bg-primary-500/5 max-sm:flex max-sm:basis-full max-sm:items-center max-sm:justify-between max-sm:gap-3 max-sm:rounded-lg max-sm:px-3 max-sm:py-1.5' => $isMe,
                                    'max-sm:text-xs max-sm:text-gray-600 max-sm:dark:text-gray-300' => ! $isMe,
                                    'max-sm:hidden' => ! $isMe && ! $allocation && ! $opinion,
                                ])>
                                    <div class="max-sm:flex max-sm:items-baseline max-sm:gap-1.5">
                                        <span class="font-medium sm:hidden">{{ $isMe ? 'Du' : $name }}</span>
                                        @if ($allocation)
                                            <span class="tabular-nums sm:block">
                                                @unless ($isMe && $canVoteHere)
                                                    <span @if ($tooltip) x-tooltip="{ content: @js($tooltip), theme: $store.theme }" @endif>{{ $symbol }}</span>
                                                @endunless
                                                {{ CartItem::formatAmount((float) $allocation->quantity, $unit) }}
                                                @if ($item->isPortioned() && filled($allocation->package_counts))
                                                    <span class="text-xs text-gray-500" x-tooltip="{ content: @js($allocation->describePackages($item).', ungeöffnet'), theme: $store.theme }">ganz</span>
                                                @endif
                                            </span>
                                            <span @class(['text-xs tabular-nums text-gray-500 sm:block', 'max-sm:hidden' => ! $isMe])>{{ Money::format((int) $allocation->share_cents) }}</span>
                                        @else
                                            <span class="text-gray-300 dark:text-gray-600">—</span>
                                            @if ($opinion && ! ($isMe && $canVoteHere))
                                                <span
                                                    class="text-xs opacity-60"
                                                    x-tooltip="{ content: @js('Meinung von '.$name.' — zählt nicht, weil '.$name.' das nicht bestellt hat'.($opinion->reason ? ': „'.$opinion->reason.'“' : '')), theme: $store.theme }"
                                                >{{ $opinion->value === VoteValue::Up ? '👍' : '👎' }}</span>
                                            @endif
                                        @endif
                                    </div>

                                    @if ($isMe && $canVoteHere)
                                        <div @class([
                                            'mt-1 flex justify-center gap-1 max-sm:mt-0',
                                            'opacity-40 transition hover:opacity-100 focus-within:opacity-100' => ! $decides->contains($userId),
                                        ])>
                                            <x-foodpecker.action :action="($this->voteUpAction)(['item' => $item->id])" />
                                            <x-foodpecker.action :action="($this->voteDownAction)(['item' => $item->id])" />
                                        </div>
                                        @if ($carriedFrom !== null)
                                            <div class="mt-0.5 text-[11px] text-gray-500 max-sm:mt-0">übernommen</div>
                                        @endif
                                    @endif

                                    @if ($isMe && $adjustable)
                                        <div class="mt-1 flex flex-wrap justify-center gap-x-2 max-sm:mt-0 [&:not(:has(*))]:hidden">
                                            <x-foodpecker.action :action="($this->adjustShareAction)(['item' => $item->id])" />
                                            <x-foodpecker.action :action="($this->withdrawShareAction)(['item' => $item->id])" />
                                        </div>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>

                {{-- On phones: the costs of the whole order, then what you pay. --}}
                <tfoot class="border-t border-gray-200 text-xs text-gray-600 max-sm:block max-sm:pt-2 dark:border-white/10 dark:text-gray-400">
                    @foreach ($costRows as $label => [$total, $shareOf])
                        <tr class="max-sm:flex max-sm:justify-between max-sm:gap-3 max-sm:py-0.5">
                            <th class="{{ $stickyCell }} py-1 pe-4 text-left font-normal max-sm:p-0">{{ $label }}</th>
                            <td class="whitespace-nowrap px-3 py-1 text-end tabular-nums max-sm:p-0">{{ Money::format($total) }}</td>
                            @foreach ($columns as $participant)
                                @php $share = $shares->get((int) $participant->user_id); @endphp
                                <td @class(['whitespace-nowrap px-3 py-1 text-center tabular-nums max-sm:hidden', 'bg-primary-500/5' => (int) $participant->user_id === $currentUserId])>
                                    {{ $share ? Money::format($shareOf($share)) : '—' }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr class="border-t border-gray-200 text-sm font-semibold text-gray-950 max-sm:mt-1 max-sm:flex max-sm:flex-wrap max-sm:justify-between max-sm:gap-x-3 max-sm:gap-y-2 max-sm:pt-2 dark:border-white/10 dark:text-white">
                        <th class="{{ $stickyCell }} text-left sm:py-2 sm:pe-4">Summe</th>
                        <td class="whitespace-nowrap text-end tabular-nums sm:px-3 sm:py-2">{{ Money::format($totals->grandTotalCents) }}</td>
                        @foreach ($columns as $participant)
                            @php
                                $share = $shares->get((int) $participant->user_id);
                                $isMe = (int) $participant->user_id === $currentUserId;
                            @endphp
                            <td @class([
                                'whitespace-nowrap px-3 text-center tabular-nums sm:py-2',
                                'bg-primary-500/5 max-sm:flex max-sm:basis-full max-sm:justify-between max-sm:rounded-lg max-sm:py-1.5' => $isMe,
                                'max-sm:hidden' => ! $isMe || ! $share,
                            ])>
                                <span class="sm:hidden">Du zahlst</span>
                                {{ $share ? Money::format($share->subtotalCents()) : '—' }}
                            </td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</x-filament::section>
