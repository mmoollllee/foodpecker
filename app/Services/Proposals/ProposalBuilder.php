<?php

namespace App\Services\Proposals;

use App\Enums\ProposalStatus;
use App\Models\CartItem;
use App\Models\OrderProposal;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\ProposalItemPackage;
use App\Models\Round;
use App\Models\RoundParticipant;
use App\Models\User;
use App\Services\Distribution\Demand;
use App\Services\Distribution\DistributionResult;
use App\Services\Distribution\Distributor;
use App\Services\Distribution\PackageOption;
use App\Services\Rounds\RoundPriceBook;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns the carts of a round into order proposals and keeps drafts in line
 * with the carts, the suppliers' feedback and the proposer's corrections:
 * amounts set by hand, fixed package counts, coarser rounding, products
 * struck for good — and shares for people who didn't order a product, to
 * fill up a package.
 *
 * Only carts of participants who were not excluded are taken into account.
 */
class ProposalBuilder
{
    public function __construct(private Distributor $distributor) {}

    /**
     * @param  array{title: string, description?: string|null}  $attributes
     */
    public function createFromCarts(Round $round, User $proposer, array $attributes): OrderProposal
    {
        return DB::transaction(function () use ($round, $proposer, $attributes): OrderProposal {
            $proposal = $round->proposals()->create([
                'proposed_by_user_id' => $proposer->id,
                'title' => $attributes['title'],
                'description' => $attributes['description'] ?? null,
                'status' => ProposalStatus::Draft,
            ]);

            $this->recalculate($proposal);

            $proposal->logActivity('created', ['title' => $proposal->title]);

            return $proposal;
        });
    }

    /**
     * Copies a proposal with its corrections — amounts set by hand, fixed
     * package counts, rounding — and recalculates it from the current carts
     * and prices. The copy starts as a draft and needs a new vote.
     */
    public function createNewVersion(OrderProposal $base, User $proposer): OrderProposal
    {
        return DB::transaction(function () use ($base, $proposer): OrderProposal {
            $base->loadMissing(['items.packages', 'items.allocations', 'round']);

            $proposal = $base->round->proposals()->create([
                'proposed_by_user_id' => $proposer->id,
                'based_on_proposal_id' => $base->id,
                'title' => $this->versionTitle($base->title),
                'description' => $base->description,
                'status' => ProposalStatus::Draft,
            ]);

            foreach ($base->items as $baseItem) {
                $item = $proposal->items()->create($baseItem->only(['product_id', 'portion_size', 'rounding_step', 'packages_fixed', 'is_dropped']));

                if ($baseItem->packages_fixed) {
                    foreach ($baseItem->packages as $package) {
                        $item->packages()->create($package->only($package->getFillable()));
                    }
                }

                foreach ($baseItem->allocations->where('is_manual', true) as $allocation) {
                    $item->allocations()->create($allocation->only(['user_id', 'quantity', 'is_manual', 'adjusted_by_user_id']));
                }
            }

            $this->recalculate($proposal);

            $proposal->logActivity('created', ['title' => $proposal->title, 'based_on' => $base->id]);

            return $proposal;
        });
    }

    /**
     * Brings a draft in line with the active carts and the round's prices:
     * products nobody orders anymore are dropped — unless somebody got a
     * share of them by hand — new ones added. Amounts set by hand and struck
     * products stay; the rest is distributed anew.
     */
    public function recalculate(OrderProposal $draft): OrderProposal
    {
        return DB::transaction(function () use ($draft): OrderProposal {
            $draft->load(['items.packages', 'items.allocations', 'round']);

            $round = $draft->round;
            $prices = RoundPriceBook::for($round);
            $cartItemsByProduct = $this->cartItemsByProduct($round);

            foreach ($draft->items as $item) {
                $this->calculateItem($item, $cartItemsByProduct->get($item->product_id, collect()), $prices, $round);
            }

            foreach ($cartItemsByProduct->except($draft->items->pluck('product_id')->all()) as $productId => $cartItems) {
                if ($cartItems->first()->product?->priceTiers->isEmpty() ?? true) {
                    continue;
                }

                $this->calculateItem($draft->items()->create(['product_id' => $productId]), $cartItems, $prices, $round);
            }

            $this->refreshShipping($draft, $prices);

            return $draft->load(['items.packages', 'items.allocations']);
        });
    }

    /**
     * Sets what somebody gets of a position by hand — or hands it back to
     * the automatic distribution with null. Somebody who didn't order the
     * product may get a share too, e.g. to fill up a package; without a
     * wish to fall back to, null or 0 takes that share away again.
     *
     * @param  User|null  $by  Who set the amount — the lead, or the person themselves.
     */
    public function setAllocation(ProposalItem $item, int $userId, ?float $quantity, ?User $by = null): ProposalItem
    {
        $this->ensureDraft($item->proposal);
        $this->ensure(! $item->isDropped(), 'Die Position ist gestrichen — nimm sie erst wieder auf.');
        $this->ensure($quantity === null || $quantity >= 0, 'Die Menge darf nicht negativ sein.');
        $this->ensure($quantity === null || $item->isWholePortions($quantity), sprintf(
            'Die Menge muss ein Vielfaches der Portion (%s) sein.',
            CartItem::formatAmount((float) $item->portion_size, $item->product?->unitLabel()),
        ));

        $round = $item->proposal->round;
        $wished = $round->activeCartItems()->where('product_id', $item->product_id)->where('user_id', $userId)->exists();
        /** @var ProposalAllocation|null $allocation */
        $allocation = $item->allocations()->where('user_id', $userId)->first();

        if (! $wished && $allocation === null) {
            $this->ensure($quantity !== null && $quantity > 0, 'Diese Person hat das Produkt nicht bestellt.');
            $this->ensureCanReceive($round, $userId);
        }

        return DB::transaction(function () use ($item, $round, $userId, $quantity, $wished, $allocation, $by): ProposalItem {
            if (! $wished && ($quantity === null || $quantity <= 0)) {
                $allocation?->delete();

                return $this->recalculateItem($item);
            }

            RoundParticipant::firstOrCreate(['round_id' => $round->id, 'user_id' => $userId]);

            $item->allocations()->updateOrCreate(['user_id' => $userId], [
                'is_manual' => $quantity !== null,
                'quantity' => round($quantity ?? 0.0, 3),
                'adjusted_by_user_id' => $quantity !== null ? $by?->id : null,
            ]);

            return $this->recalculateItem($item);
        });
    }

    /**
     * Puts a product nobody asked for into a draft, with a share for
     * somebody — e.g. when a member asks for it after the shopping ended.
     */
    public function addProduct(OrderProposal $draft, Product $product, int $userId, float $quantity, ?User $by = null): ProposalItem
    {
        $this->ensureDraft($draft);
        $round = $draft->round;

        $this->ensure($round->availableProductsForCart()->whereKey($product->id)->exists(), 'Dieses Produkt ist in dieser Runde nicht bestellbar.');
        $this->ensure($product->priceTiers()->exists(), 'Für dieses Produkt ist keine Gebindegröße angelegt.');
        $this->ensure(! $draft->items()->where('product_id', $product->id)->exists(), 'Das Produkt ist schon im Vorschlag.');
        $this->ensure($quantity > 0, 'Die Menge muss größer als 0 sein.');
        $this->ensure($product->isWholePortions($quantity), sprintf(
            'Die Menge muss ein Vielfaches der Portion (%s) sein.',
            CartItem::formatAmount((float) $product->portion_size, $product->unitLabel()),
        ));
        $this->ensureCanReceive($round, $userId);

        return DB::transaction(function () use ($draft, $round, $product, $userId, $quantity, $by): ProposalItem {
            RoundParticipant::firstOrCreate(['round_id' => $round->id, 'user_id' => $userId]);

            $item = $draft->items()->create(['product_id' => $product->id]);
            $item->allocations()->create([
                'user_id' => $userId,
                'quantity' => round($quantity, 3),
                'is_manual' => true,
                'adjusted_by_user_id' => $by?->id,
            ]);

            $item = $this->recalculateItem($item);
            $this->refreshShipping($draft, RoundPriceBook::for($round));

            return $item;
        });
    }

    /**
     * Strikes a product from a draft for good — nothing is ordered, and
     * everybody who ordered it decides on that — or takes it back in, as
     * the carts want it.
     */
    public function setDropped(ProposalItem $item, bool $dropped): ProposalItem
    {
        $this->ensureDraft($item->proposal);

        return DB::transaction(function () use ($item, $dropped): ProposalItem {
            $item->update([
                'is_dropped' => $dropped,
                'packages_fixed' => false,
                'rounding_step' => $dropped ? null : $item->rounding_step,
            ]);

            // Amounts set by hand belonged to the position as it was.
            $item->allocations()->update(['is_manual' => false, 'adjusted_by_user_id' => null]);

            $item = $this->recalculateItem($item);
            $this->refreshShipping($item->proposal, RoundPriceBook::for($item->proposal->round));

            return $item;
        });
    }

    /**
     * Fixes how many packages of each size are ordered — or lets the
     * cheapest combination be found again with null.
     *
     * @param  array<int, int>|null  $countsByTierId
     */
    public function setPackageCounts(ProposalItem $item, ?array $countsByTierId): ProposalItem
    {
        $this->ensureDraft($item->proposal);
        $this->ensure($item->isPortioned(), 'Bei ganzen Packungen ergibt sich die Anzahl aus den Wünschen.');

        return DB::transaction(function () use ($item, $countsByTierId): ProposalItem {
            if ($countsByTierId === null) {
                $item->update(['packages_fixed' => false]);

                return $this->recalculateItem($item);
            }

            $tiers = $item->product->tiersFor($item->proposal->round->group_id)->keyBy('id');
            $counts = collect($countsByTierId)
                ->mapWithKeys(fn (mixed $count, int|string $tierId): array => [(int) $tierId => max(0, (int) $count)])
                ->filter(fn (int $count, int $tierId): bool => $count > 0 && $tiers->has($tierId));

            $this->ensure($counts->isNotEmpty(), 'Bitte mindestens ein Gebinde bestellen.');

            $available = collect(RoundPriceBook::for($item->proposal->round)->optionsFor($item->product))
                ->filter(fn (PackageOption $option): bool => $option->available)
                ->pluck('priceTierId');

            foreach ($counts->keys() as $tierId) {
                $this->ensure($available->contains($tierId), '„'.$tiers->get($tierId)->label.'“ ist laut Lieferant nicht lieferbar.');
            }

            $item->packages()->delete();

            foreach ($counts as $tierId => $count) {
                /** @var PriceTier $tier */
                $tier = $tiers->get($tierId);

                $item->packages()->create([
                    'price_tier_id' => $tier->id,
                    'label' => $tier->label,
                    'package_amount' => $tier->package_amount,
                    'price_cents' => $tier->price_cents,
                    'list_price_cents' => $tier->price_cents,
                    'count' => $count,
                ]);
            }

            $item->update(['packages_fixed' => true]);

            return $this->recalculateItem($item);
        });
    }

    /**
     * Distributes the flexible shares of a position in coarser steps, e.g.
     * half kilograms — or in portions again with null.
     */
    public function setRounding(ProposalItem $item, ?float $step): ProposalItem
    {
        $this->ensureDraft($item->proposal);
        $this->ensure($item->isPortioned(), 'Ganze Packungen lassen sich nicht runden.');
        $this->ensure($step === null || $step > 0, 'Bitte eine Schrittweite größer als 0 wählen.');

        $item->update(['rounding_step' => $step]);

        return $this->recalculateItem($item);
    }

    public function recalculateItem(ProposalItem $item): ProposalItem
    {
        $item->load(['packages', 'allocations', 'proposal.round']);

        $cartItems = $this->cartItemsByProduct($item->proposal->round, $item->product_id)->get($item->product_id, collect());

        if (! $this->calculateItem($item, $cartItems, RoundPriceBook::for($item->proposal->round), $item->proposal->round)) {
            return $item;
        }

        return $item->load(['packages', 'allocations']);
    }

    /**
     * @param  Collection<int, CartItem>  $cartItems  The product's active wishes.
     * @return bool Whether the position is still there.
     */
    private function calculateItem(ProposalItem $item, Collection $cartItems, RoundPriceBook $prices, Round $round): bool
    {
        $item->loadMissing(['packages', 'allocations']);
        /** @var Product $product */
        $product = $cartItems->first()?->product ?? $item->product;
        $product->loadMissing(['priceTiers', 'groupPriceTiers']);
        $round->loadMissing('participants');

        $manual = $item->allocations->where('is_manual', true)->keyBy('user_id');
        $demands = $cartItems
            ->map(fn (CartItem $cartItem): Demand => Demand::fromCartItem(
                $cartItem,
                $manual->has($cartItem->user_id) ? (float) $manual->get($cartItem->user_id)->quantity : null,
            ))
            ->values()
            ->all();

        // Shares for people without a wish, set by hand — not for excluded people.
        $wisherIds = $cartItems->map(fn (CartItem $cartItem): int => (int) $cartItem->user_id)->all();
        $excludedIds = $round->participants->where('removed', true)->map(fn ($participant): int => (int) $participant->user_id)->all();

        foreach ($manual as $userId => $allocation) {
            if (! in_array((int) $userId, $wisherIds, true) && ! in_array((int) $userId, $excludedIds, true) && (float) $allocation->quantity > 0) {
                $demands[] = new Demand((int) $userId, (float) $allocation->quantity, (float) $allocation->quantity, manualQuantity: (float) $allocation->quantity);
            }
        }

        if ($demands === []) {
            $item->delete();

            return false;
        }

        // Struck by hand — or everybody who ordered it set to nothing.
        if ($item->is_dropped || collect($demands)->every(fn (Demand $demand): bool => $demand->isManual() && $demand->wantedMin() <= 0.0005)) {
            $this->storeDropped($item, $product, $cartItems);

            return true;
        }

        $fixedCounts = $item->packages_fixed
            ? $item->packages->filter(fn (ProposalItemPackage $package): bool => $package->price_tier_id !== null)->pluck('count', 'price_tier_id')->all()
            : null;

        // Fixed sizes that can't be delivered anymore leave nothing to fix — find the best mix again.
        if ($fixedCounts === []) {
            $fixedCounts = null;
            $item->packages_fixed = false;
        }

        $result = $this->distributor->distribute(
            $demands,
            $prices->optionsFor($product),
            $product->portionSize(),
            $product->unitLabel(),
            $fixedCounts,
            $product->isPortioned() && $item->rounding_step !== null ? (float) $item->rounding_step : null,
            $round->quantityTolerance(),
        );

        // Nobody needs anything and no package fits the wishes: nothing to order.
        if ($result->mix->isEmpty() && collect($demands)->every(fn (Demand $demand): bool => $demand->wantedMin() <= 0.0005)) {
            $item->delete();

            return false;
        }

        $this->store($item, $product, $result);

        return true;
    }

    /**
     * A struck position orders nothing; everybody who ordered the product
     * keeps a say with a share of nothing.
     *
     * @param  Collection<int, CartItem>  $cartItems
     */
    private function storeDropped(ProposalItem $item, Product $product, Collection $cartItems): void
    {
        $item->packages()->delete();
        $item->allocations()->delete();
        $item->votes()->delete();

        foreach ($cartItems->unique('user_id') as $cartItem) {
            $item->allocations()->create(['user_id' => $cartItem->user_id, 'quantity' => 0, 'share_cents' => 0]);
        }

        $item->fill([
            'is_dropped' => true,
            'portion_size' => $product->portionSize(),
            'rounding_step' => null,
            'packages_fixed' => false,
            'total_price_cents' => 0,
            'notes' => null,
        ])->save();

        $item->unsetRelation('packages')->unsetRelation('allocations');
    }

    /**
     * Saves packages and allocations of a position. Votes are dropped: they
     * were given for other amounts.
     */
    private function store(ProposalItem $item, Product $product, DistributionResult $result): void
    {
        $item->packages()->delete();
        $packageIds = [];

        foreach ($result->mix->lines as $line) {
            $option = $line['option'];

            $package = $item->packages()->create([
                'price_tier_id' => $option->priceTierId,
                'label' => $option->label,
                'article_number' => $option->articleNumber,
                'package_amount' => $option->amount,
                'price_cents' => $option->priceCents,
                'list_price_cents' => $option->listPriceCents,
                'min_order_packages' => $option->minOrderPackages,
                'count' => $line['count'],
            ]);

            $packageIds[(int) $option->priceTierId] = $package->id;
        }

        $setBy = $item->allocations->where('is_manual', true)->pluck('adjusted_by_user_id', 'user_id');

        $item->allocations()->delete();
        $item->votes()->delete();

        foreach ($result->allocations as $line) {
            $item->allocations()->create([
                'user_id' => $line->userId,
                'quantity' => round($line->allocatedQuantity, 3),
                'share_cents' => $line->shareCents,
                'is_manual' => $line->manual,
                'adjusted_by_user_id' => $line->manual ? $setBy->get($line->userId) : null,
                'package_counts' => $line->packageCounts === []
                    ? null
                    : collect($line->packageCounts)->mapWithKeys(fn (int $count, int $tierId): array => [$packageIds[$tierId] ?? $tierId => $count])->all(),
            ]);
        }

        $item->fill([
            'portion_size' => $product->portionSize(),
            'rounding_step' => $product->isPortioned() ? $item->rounding_step : null,
            'packages_fixed' => $product->isPortioned() && $item->packages_fixed,
            'total_price_cents' => $result->totalPriceCents(),
            'notes' => $result->notes === [] ? null : implode("\n", $result->notes),
        ])->save();

        $item->unsetRelation('packages')->unsetRelation('allocations');
    }

    /**
     * Shipping and credits of the suppliers something is ordered from.
     */
    private function refreshShipping(OrderProposal $draft, RoundPriceBook $prices): void
    {
        $supplierIds = $draft->items()->with('product')->where('is_dropped', false)->get()
            ->map(fn (ProposalItem $item): ?int => $item->product?->supplier_id)
            ->filter()
            ->all();

        $draft->update([
            'shipping_by_supplier' => $prices->shippingFor($supplierIds),
            'credit_by_supplier' => $prices->creditFor($supplierIds),
        ]);
    }

    /**
     * Only members of the group who weren't excluded from the round can
     * get something.
     */
    private function ensureCanReceive(Round $round, int $userId): void
    {
        $user = User::find($userId);

        $this->ensure($user !== null && $round->group->hasMember($user), 'Nur Mitglieder der Gruppe können etwas bekommen.');
        $this->ensure(! $round->isExcluded($user), 'Diese Person wurde aus der Runde ausgeschlossen.');
    }

    /**
     * @return Collection<int, Collection<int, CartItem>>
     */
    private function cartItemsByProduct(Round $round, ?int $productId = null): Collection
    {
        return $round->activeCartItems()
            ->when($productId !== null, fn ($query) => $query->where('product_id', $productId))
            ->with(['product.priceTiers', 'product.groupPriceTiers', 'product.supplier', 'user'])
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            ->toBase();
    }

    private function ensureDraft(OrderProposal $proposal): void
    {
        $this->ensure($proposal->isDraft(), 'Nur Entwürfe lassen sich anpassen — für Änderungen gibt es eine neue Version.');
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['proposal' => $message]);
        }
    }

    private function versionTitle(string $title): string
    {
        if (preg_match('/^(.*) \(Version (\d+)\)$/', $title, $matches) === 1) {
            return $matches[1].' (Version '.((int) $matches[2] + 1).')';
        }

        return $title.' (Version 2)';
    }
}
