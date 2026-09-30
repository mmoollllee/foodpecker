<?php

namespace App\Services\Rounds;

use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\ProposalItem;
use App\Models\Round;
use App\Models\User;
use App\Services\Estimates\PriceEstimator;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What members have in their carts for the next round: cart items without
 * a round. A round that is shopping takes them over as far as they fit;
 * wishes a round doesn't order go back into the carts, so they count again
 * next time — until a package fills up.
 */
class NextRoundItems
{
    public function __construct(
        private CartService $carts,
        private PriceEstimator $estimator,
    ) {}

    /**
     * When the round starts shopping — or its selection or participant
     * limit changes while it is — every wish for the next round that fits
     * goes into the round, flagged until its owner looked at it and dated
     * as it was. With a participant limit, whoever put it into the cart
     * first gets in first; the rest waits for the next round. Nobody has a
     * product both in the round and waiting for the next one: the cart
     * holds every product only once.
     *
     * @return int How many wishes the round took over.
     */
    public function carryInto(Round $round): int
    {
        // Without loaded relations, so every wish sees who takes part by now.
        $round = $round->fresh();
        $memberIds = $this->memberIds($round->group);
        $carried = 0;

        $items = $round->group->nextRoundItems()
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            if (! in_array((int) $item->user_id, $memberIds, true)) {
                continue;
            }

            try {
                // Saving it into the round removes it from the cart for the next round.
                DB::transaction(fn () => $this->carts->save($round, $item->user, $item->wish())
                    ->forceFill(['created_at' => $item->created_at, 'carried_over_at' => now()])
                    ->save());
            } catch (ValidationException) {
                continue;
            }

            $carried++;
        }

        if ($carried > 0) {
            $round->logActivity('cart_items_carried_over', ['count' => $carried]);
        }

        return $carried;
    }

    /**
     * Once the final order is chosen, a wish it doesn't fill — the product
     * was struck, or the person gets none of it — goes back into the cart
     * for the next round.
     */
    public function returnUnordered(Round $round): int
    {
        $received = $round->chosenProposal()->with('items.allocations')->first()?->items
            ->reject(fn (ProposalItem $item): bool => $item->isDropped())
            ->flatMap(fn (ProposalItem $item): Collection => $item->allocations
                ->filter(fn ($allocation): bool => (float) $allocation->quantity > 0)
                ->map(fn ($allocation): string => $item->product_id.':'.$allocation->user_id))
            ->flip() ?? collect();

        return $this->returnWishes($round, fn (CartItem $item): bool => ! $received->has($item->product_id.':'.$item->user_id));
    }

    /**
     * A cancelled round orders nothing: every wish goes back into the cart
     * for the next round.
     */
    public function returnAll(Round $round): int
    {
        return $this->returnWishes($round, fn (): bool => true);
    }

    /**
     * Why each of the person's wishes for the next round is not in the round
     * that is shopping — keyed by cart item.
     *
     * @param  Collection<int, CartItem>  $items  The person's wishes for the next round.
     * @return Collection<int, string>
     */
    public function reasonsFor(Round $round, User $user, Collection $items): Collection
    {
        $productIds = $items->pluck('product_id');
        $available = Product::visibleTo($round->group)->whereIn('products.id', $productIds)->pluck('products.id')->all();
        $sold = $round->availableProductsForCart()->whereIn('products.id', $productIds)->pluck('products.id')->all();

        return $items->mapWithKeys(fn (CartItem $item): array => [$item->id => match (true) {
            ! in_array((int) $item->product_id, $available, true) => 'Gibt es nicht mehr im Sortiment der Gruppe.',
            ! in_array((int) $item->product_id, $sold, true) => 'Nicht im Sortiment dieser Runde.',
            default => $this->carts->problemWith($round, $user, $item->wish())
                ?? 'Passt jetzt in diese Runde — „Ändern“ und speichern legt es hinein.',
        }]);
    }

    /**
     * For the dialog that starts a round: the wishes for the next round of
     * how many people it takes over as far as they fit — those it can order
     * at all — and how many keep waiting.
     *
     * @return array{items: int, people: int, staying: int}
     */
    public function preview(Round $round): array
    {
        $items = $round->group->nextRoundItems()->whereIn('user_id', $this->memberIds($round->group))->get(['id', 'user_id', 'product_id']);
        $sold = $round->availableProductsForCart()->whereIn('products.id', $items->pluck('product_id'))->pluck('products.id')->all();
        $taken = $items->filter(fn (CartItem $item): bool => in_array((int) $item->product_id, $sold, true));

        return [
            'items' => $taken->count(),
            'people' => $taken->pluck('user_id')->unique()->count(),
            'staying' => $items->count() - $taken->count(),
        ];
    }

    /**
     * The carts for the group's next round, at a glance.
     *
     * @return array{items: int, people: int, goods_cents: int}
     */
    public function summaryFor(Group $group): array
    {
        $items = $group->nextRoundItems()->get(['id', 'user_id']);

        return [
            'items' => $items->count(),
            'people' => $items->pluck('user_id')->unique()->count(),
            'goods_cents' => $items->isEmpty() ? 0 : $this->estimator->estimateNextRound($group)->goodsCents(),
        ];
    }

    /**
     * Copies the round's wishes that `$returns` picks back into the carts for
     * the next round — from the date they were made. Excluded people and
     * former members get nothing back, and a product somebody put into the
     * cart for the next round in the meantime stays as it is.
     *
     * @param  Closure(CartItem): bool  $returns
     */
    private function returnWishes(Round $round, Closure $returns): int
    {
        $memberIds = $this->memberIds($round->group);
        $waiting = $round->group->nextRoundItems()
            ->get(['user_id', 'product_id'])
            ->mapWithKeys(fn (CartItem $item): array => [$item->user_id.':'.$item->product_id => true]);
        $returned = 0;

        foreach ($round->activeCartItems()->orderBy('id')->get() as $item) {
            if (! $returns($item) || ! in_array((int) $item->user_id, $memberIds, true) || $waiting->has($item->user_id.':'.$item->product_id)) {
                continue;
            }

            $copy = new CartItem([
                ...$item->wish(),
                'group_id' => $round->group_id,
                'user_id' => $item->user_id,
                'returned_from_round_id' => $round->id,
            ]);
            $copy->created_at = $item->created_at;
            $copy->save();
            $returned++;
        }

        if ($returned > 0) {
            $round->logActivity('cart_items_returned', ['count' => $returned]);
        }

        return $returned;
    }

    /**
     * @return array<int, int>
     */
    private function memberIds(Group $group): array
    {
        return $group->members()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
    }
}
