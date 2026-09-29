<?php

namespace App\Services\Rounds;

use App\Models\OrderProposal;
use App\Models\Pickup;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who gets what from the final order: one block per person for handing
 * the goods out — in the order of the pickup dates — and per product how
 * the packages are split up. Where less arrived, it shows what is really
 * there to hand out; packages that go to one person whole stay closed.
 */
class PackingList
{
    /**
     * @return Collection<int, array{user: User, pickup: ?Pickup, lines: Collection<int, array{product: string, quantity: float, ordered: float, note: ?string, unit: string, packages: string, portioned: bool, whole: bool}>}>
     */
    public function peopleFor(Round $round): Collection
    {
        $proposal = $this->finalOrder($round);

        if ($proposal === null) {
            return collect();
        }

        $pickups = $round->pickups()->with('pickupDate')->get()->keyBy('user_id');

        return $proposal->items
            ->flatMap(fn (ProposalItem $item): Collection => $item->allocations
                ->filter(fn (ProposalAllocation $allocation): bool => (float) $allocation->quantity > 0)
                ->map(fn (ProposalAllocation $allocation): array => ['item' => $item, 'allocation' => $allocation]))
            ->groupBy(fn (array $entry): int => (int) $entry['allocation']->user_id)
            ->map(function (Collection $entries, int $userId) use ($pickups): array {
                $user = $entries->first()['allocation']->user;

                return [
                    'user' => $user,
                    'pickup' => $pickups->get($userId),
                    'lines' => $entries
                        ->map(fn (array $entry): array => [
                            'product' => $entry['item']->product?->name ?? '—',
                            'quantity' => $entry['allocation']->deliveredQuantity(),
                            'ordered' => (float) $entry['allocation']->quantity,
                            'note' => $entry['item']->delivery_note,
                            'unit' => $entry['item']->product?->unitLabel() ?? '',
                            'packages' => $entry['item']->isPortioned() && blank($entry['allocation']->package_counts)
                                ? $entry['item']->describeSharedPackages()
                                : $entry['allocation']->describePackages($entry['item']),
                            'portioned' => $entry['item']->isPortioned(),
                            'whole' => $entry['item']->isPortioned() && filled($entry['allocation']->package_counts),
                        ])
                        ->sortBy('product')
                        ->values(),
                ];
            })
            ->sortBy(fn (array $person): array => [
                $person['pickup']?->pickupDate === null,
                $person['pickup']?->pickupDate?->scheduled_at?->timestamp ?? 0,
                $person['user']?->first_name,
            ])
            ->values();
    }

    /**
     * Per product what was ordered and who gets how much of it.
     *
     * @return Collection<int, array{product: string, unit: string, packages: string, total: float, ordered: float, note: ?string, leftover: float, shares: Collection<int, array{name: string, quantity: float, whole: bool}>}>
     */
    public function productsFor(Round $round): Collection
    {
        $proposal = $this->finalOrder($round);

        if ($proposal === null) {
            return collect();
        }

        return $proposal->items
            ->reject(fn (ProposalItem $item): bool => $item->isDropped())
            ->map(fn (ProposalItem $item): array => [
                'product' => $item->product?->name ?? '—',
                'unit' => $item->product?->unitLabel() ?? '',
                'packages' => $item->describePackages(),
                'total' => $item->deliveredQuantity(),
                'ordered' => $item->totalQuantity(),
                'note' => $item->delivery_note,
                'leftover' => max(0.0, $item->deliveredQuantity() - (float) $item->allocations->sum(fn (ProposalAllocation $allocation): float => $allocation->deliveredQuantity())),
                'shares' => $item->allocations
                    ->filter(fn (ProposalAllocation $allocation): bool => (float) $allocation->quantity > 0)
                    ->map(fn (ProposalAllocation $allocation): array => [
                        'name' => $allocation->user?->first_name ?? '—',
                        'quantity' => $allocation->deliveredQuantity(),
                        'whole' => $item->isPortioned() && filled($allocation->package_counts),
                    ])
                    ->sortBy('name')
                    ->values(),
            ])
            ->sortBy('product')
            ->values();
    }

    private function finalOrder(Round $round): ?OrderProposal
    {
        return $round->chosenProposal()
            ->with(['items.product', 'items.packages', 'items.allocations.user'])
            ->first();
    }
}
