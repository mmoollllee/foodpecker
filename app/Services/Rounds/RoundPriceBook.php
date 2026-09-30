<?php

namespace App\Services\Rounds;

use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Round;
use App\Models\RoundPackagePrice;
use App\Models\RoundSupplier;
use App\Services\Distribution\PackageOption;
use Illuminate\Support\Collection;

/**
 * The prices a round calculates with: the catalog's list prices — and those
 * of the sizes the round's group arranged with a supplier — replaced by
 * what the suppliers confirmed for this round.
 */
class RoundPriceBook
{
    /**
     * @param  Collection<int, RoundPackagePrice>  $confirmed  Keyed by price tier id.
     * @param  Collection<int, RoundSupplier>  $suppliers  Keyed by supplier id.
     */
    private function __construct(
        private Collection $confirmed,
        private Collection $suppliers,
        private ?int $groupId = null,
    ) {}

    /**
     * A round's prices — or, for the carts of a group's next round, the
     * group's list prices: no supplier has confirmed anything yet.
     */
    public static function for(Round|Group $roundOrGroup): self
    {
        if ($roundOrGroup instanceof Group) {
            return new self(collect(), collect(), $roundOrGroup->id);
        }

        return new self(
            $roundOrGroup->packagePrices()->get()->keyBy('price_tier_id'),
            $roundOrGroup->roundSuppliers()->get()->keyBy('supplier_id'),
            $roundOrGroup->group_id,
        );
    }

    /**
     * Package sizes of a product as they can be ordered in the round.
     *
     * @param  bool  $listPrices  Ignore the suppliers' feedback, e.g. to show what it changed.
     * @return array<int, PackageOption>
     */
    public function optionsFor(Product $product, bool $listPrices = false): array
    {
        return $product->tiersFor($this->groupId)
            ->map(function (PriceTier $tier) use ($listPrices): PackageOption {
                $confirmed = $listPrices ? null : $this->confirmed->get($tier->id);

                return PackageOption::fromTier($tier, $confirmed?->price_cents, $confirmed?->is_available ?? true);
            })
            ->values()
            ->all();
    }

    /**
     * Shipping per supplier, as far as the suppliers named it.
     *
     * @param  array<int, int>  $supplierIds
     * @return array<int, int> supplier id => cents
     */
    public function shippingFor(array $supplierIds): array
    {
        $shipping = [];

        foreach (array_unique($supplierIds) as $supplierId) {
            $cents = $this->suppliers->get($supplierId)?->shipping_cents;

            // 0 is an answer, too: free shipping.
            if ($cents !== null) {
                $shipping[$supplierId] = (int) $cents;
            }
        }

        return $shipping;
    }

    /**
     * Credits per supplier, e.g. for returned deposit buckets — only where
     * a supplier credits something.
     *
     * @param  array<int, int>  $supplierIds
     * @return array<int, int> supplier id => cents
     */
    public function creditFor(array $supplierIds): array
    {
        $credits = [];

        foreach (array_unique($supplierIds) as $supplierId) {
            $cents = (int) $this->suppliers->get($supplierId)?->credit_cents;

            if ($cents > 0) {
                $credits[$supplierId] = $cents;
            }
        }

        return $credits;
    }
}
