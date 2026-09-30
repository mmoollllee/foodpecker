<?php

namespace App\Services\Estimates;

use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Services\Distribution\Demand;
use App\Services\Distribution\Distributor;
use App\Services\Distribution\PackageMixer;
use App\Services\Distribution\PackageOption;
use App\Services\Rounds\RoundPriceBook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Estimates what the wishes of a round would cost if it were ordered now,
 * with the same package combinations the order proposal will use — while
 * shopping, and to show what the suppliers' feedback changed. The carts
 * for a group's next round are estimated the same way, with the group's
 * list prices and without fees: they come with the round.
 */
class PriceEstimator
{
    public function __construct(
        private Distributor $distributor,
        private PackageMixer $mixer,
    ) {}

    /**
     * @param  bool  $listPrices  Ignore what the suppliers confirmed for the round.
     */
    public function estimate(Round $round, bool $listPrices = false): RoundEstimate
    {
        return $this->estimateItems($round, $round->activeCartItems(), $listPrices);
    }

    /**
     * What the carts for the group's next round would cost with today's
     * list prices — goods only, and only for products the group can still
     * order.
     */
    public function estimateNextRound(Group $group): RoundEstimate
    {
        return $this->estimateItems($group, $group->nextRoundItems()->whereIn('product_id', Product::visibleTo($group)->select('products.id')));
    }

    /**
     * @param  HasMany<CartItem, covariant Model>  $items
     */
    private function estimateItems(Round|Group $roundOrGroup, HasMany $items, bool $listPrices = false): RoundEstimate
    {
        $prices = RoundPriceBook::for($roundOrGroup);
        $products = [];

        $cartItemsByProduct = $items
            ->with(['product.priceTiers', 'product.groupPriceTiers'])
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        foreach ($cartItemsByProduct as $productId => $cartItems) {
            $product = $cartItems->first()->product;

            if ($product === null || $product->priceTiers->isEmpty()) {
                continue;
            }

            $options = $prices->optionsFor($product, $listPrices);

            $products[$productId] = new ProductEstimate($product, $options, $this->distributor->distribute(
                $cartItems->map(fn (CartItem $cartItem): Demand => Demand::fromCartItem($cartItem))->values()->all(),
                $options,
                $product->portionSize(),
                $product->unitLabel(),
                tolerance: $roundOrGroup->quantityTolerance(),
            ));
        }

        return new RoundEstimate($roundOrGroup instanceof Round ? $roundOrGroup : null, $products);
    }

    /**
     * What a wish would cost the person, fees included, with the wishes of
     * everybody else in the round — the moment the amount is typed in. The
     * typed amount stays as typed; the round's tolerance only moves the
     * others. For the next round, it is priced with what the others have in
     * their carts for it, without fees.
     *
     * @param  int|null  $preferredTierId  The pack size, for products that go out in whole packages anyway.
     * @param  bool  $wholePackages  An exact amount of a product that is weighed out comes in unopened packages.
     * @return array{from: int, to: int, perUnit: float|null}|null Cents; per unit at the upper amount — of the group's packages, or of the person's own whole packages.
     */
    public function estimateWish(Round|Group $roundOrGroup, Product $product, int $userId, float $min, float $max, ?int $preferredTierId = null, bool $wholePackages = false): ?array
    {
        $product->loadMissing(['priceTiers', 'groupPriceTiers']);

        if ($product->priceTiers->isEmpty() || $max <= 0) {
            return null;
        }

        $options = RoundPriceBook::for($roundOrGroup)->optionsFor($product);
        $others = ($roundOrGroup instanceof Round ? $roundOrGroup->activeCartItems() : $roundOrGroup->nextRoundItems())
            ->where('product_id', $product->id)
            ->where('user_id', '!=', $userId)
            ->orderBy('id')
            ->get()
            ->map(fn (CartItem $cartItem): Demand => Demand::fromCartItem($cartItem))
            ->values()
            ->all();

        $distribution = fn (float $amount) => $this->distributor->distribute(
            [...$others, new Demand($userId, $amount, $amount, $preferredTierId, adjustable: false, wholePackages: $wholePackages)],
            $options,
            $product->portionSize(),
            $product->unitLabel(),
            tolerance: $roundOrGroup->quantityTolerance(),
        );

        $upper = $distribution($max);
        $lower = $min === $max ? $upper : $distribution($min);
        $estimate = new RoundEstimate($roundOrGroup instanceof Round ? $roundOrGroup : null, []);
        $mine = $upper->allocationFor($userId);

        $perUnit = match (true) {
            $product->isPortioned() && $mine !== null && $mine->packageCounts !== [] && $mine->allocatedQuantity > 0 => $mine->shareCents / $mine->allocatedQuantity,
            $upper->totalQuantity() > 0 => $upper->totalPriceCents() / $upper->totalQuantity(),
            default => null,
        };

        return [
            'from' => $estimate->withFees($lower->allocationFor($userId)?->shareCents ?? 0),
            'to' => $estimate->withFees($mine?->shareCents ?? 0),
            'perUnit' => $perUnit,
        ];
    }

    /**
     * Price of an amount between min and max for one person, in cents: at
     * the group's price per unit for portions, for whole packages at the
     * price of the packages that fit.
     *
     * @return array{0: int, 1: int}|null
     */
    public function rangeFor(ProductEstimate $estimate, float $min, float $max): ?array
    {
        if ($estimate->product->isPortioned()) {
            $perUnit = $estimate->pricePerUnitCents() ?? $this->cheapestPerUnit($estimate);

            return $perUnit === null ? null : [(int) round($min * $perUnit), (int) round($max * $perUnit)];
        }

        $options = array_map(fn (PackageOption $option): PackageOption => $option->withoutMinimumOrder(), $estimate->options);
        $low = $this->mixer->best($options, $min, $min);
        $high = $this->mixer->best($options, $max, $max);

        return $low->isEmpty() && $high->isEmpty() ? null : [$low->totalPriceCents(), $high->totalPriceCents()];
    }

    private function cheapestPerUnit(ProductEstimate $estimate): ?float
    {
        $prices = array_map(fn (PackageOption $option): float => $option->pricePerUnitCents(), array_filter($estimate->options, fn (PackageOption $option): bool => $option->available));

        return $prices === [] ? null : min($prices);
    }
}
