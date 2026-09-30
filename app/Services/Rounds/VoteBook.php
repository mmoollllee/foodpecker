<?php

namespace App\Services\Rounds;

use App\Enums\VoteValue;
use App\Models\OrderProposal;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\ProposalItemPackage;
use Illuminate\Support\Collection;

/**
 * The votes people gave in a round, by product and person — so a vote
 * counts for every proposal that gives the person the same share: the same
 * amount (for whole packages the same packs, also whether a weighed-out
 * product comes in unopened packages) costing at most 2 % more than the
 * share they voted on. A new version or counter-proposal then only needs
 * the votes of the people whose share changed noticeably — not for a few
 * cents when the rest of a package is spread anew. If somebody voted on the
 * same share in several proposals, their latest vote counts.
 */
final class VoteBook
{
    private const QUANTITY_EPSILON = 0.0005;

    /**
     * How much more a share may cost than the one voted on.
     */
    private const PRICE_TOLERANCE_PERCENT = 2;

    /**
     * A rounding difference is no price change, however small the share.
     */
    private const PRICE_TOLERANCE_CENTS = 1;

    /**
     * @param  array<string, list<array{item_id: int, proposal_id: int, quantity: float, share_cents: int, packages: string, value: VoteValue, reason: ?string, voted_at: int, vote_id: int}>>  $entries  Keyed by "product id-user id".
     */
    private function __construct(private array $entries) {}

    /**
     * @param  Collection<int, OrderProposal>  $proposals  The round's proposals with items, packages, allocations and votes.
     */
    public static function fromProposals(Collection $proposals): self
    {
        $entries = [];

        foreach ($proposals as $proposal) {
            if ($proposal->isDraft()) {
                continue;
            }

            foreach ($proposal->items as $item) {
                foreach ($item->votes as $vote) {
                    $allocation = $item->allocations->firstWhere('user_id', $vote->user_id);

                    // Opinions on positions somebody didn't order decide nothing — here neither.
                    if ($allocation === null) {
                        continue;
                    }

                    $entries[$item->product_id.'-'.$vote->user_id][] = [
                        'item_id' => (int) $item->id,
                        'proposal_id' => (int) $proposal->id,
                        'quantity' => (float) $allocation->quantity,
                        'share_cents' => (int) $allocation->share_cents,
                        'packages' => self::packagesOf($item, $allocation),
                        'value' => $vote->value,
                        'reason' => $vote->reason,
                        'voted_at' => (int) $vote->updated_at?->getTimestamp(),
                        'vote_id' => (int) $vote->id,
                    ];
                }
            }
        }

        return new self($entries);
    }

    /**
     * The latest vote the person gave in another proposal on the same share
     * they get in this item — or null if they never voted on that share.
     *
     * @return array{item_id: int, proposal_id: int, value: VoteValue, reason: ?string}|null
     */
    public function carriedOverVote(ProposalItem $item, ProposalAllocation $allocation): ?array
    {
        $latest = null;

        foreach ($this->entries[$item->product_id.'-'.$allocation->user_id] ?? [] as $entry) {
            if ($entry['item_id'] === (int) $item->id || ! $this->isSameShare($entry, $item, $allocation)) {
                continue;
            }

            if ($latest === null || [$entry['voted_at'], $entry['vote_id']] > [$latest['voted_at'], $latest['vote_id']]) {
                $latest = $entry;
            }
        }

        return $latest === null ? null : [
            'item_id' => $latest['item_id'],
            'proposal_id' => $latest['proposal_id'],
            'value' => $latest['value'],
            'reason' => $latest['reason'],
        ];
    }

    /**
     * @param  array{quantity: float, share_cents: int, packages: string}  $entry
     */
    private function isSameShare(array $entry, ProposalItem $item, ProposalAllocation $allocation): bool
    {
        return abs($entry['quantity'] - (float) $allocation->quantity) < self::QUANTITY_EPSILON
            && (int) $allocation->share_cents <= $entry['share_cents'] + self::priceTolerance($entry['share_cents'])
            && $entry['packages'] === self::packagesOf($item, $allocation);
    }

    /**
     * E.g. 30 cents on a share of 15 € — measured against the price the
     * person voted on, so small steps can't add up unnoticed.
     */
    private static function priceTolerance(int $shareCents): int
    {
        return max(self::PRICE_TOLERANCE_CENTS, intdiv($shareCents * self::PRICE_TOLERANCE_PERCENT, 100));
    }

    /**
     * Which packs a person gets whole, e.g. "2 kg Packung×1|250 g
     * Packung×2" — or nothing when their share is weighed out, so only the
     * amount matters.
     */
    private static function packagesOf(ProposalItem $item, ProposalAllocation $allocation): string
    {
        if (blank($allocation->package_counts)) {
            return '';
        }

        return collect($allocation->package_counts)
            ->mapWithKeys(fn (int $count, int|string $packageId): array => [
                ($item->packages->first(fn (ProposalItemPackage $package): bool => (int) $package->id === (int) $packageId)?->label ?? '?') => $count,
            ])
            ->sortKeys()
            ->map(fn (int $count, string $label): string => $label.'×'.$count)
            ->implode('|');
    }
}
