<?php

namespace App\Services\Rounds;

use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Services\Distribution\Distributor;
use App\Services\Distribution\PackageMix;
use App\Services\Distribution\PackageOption;

/**
 * Whole packages of a product that is shared out in portions: who wants
 * exactly what some packages hold — 25 kg of rice, and the sack holds
 * 25 kg; 30 kg as a sack and a 5 kg bag — may get them unopened instead of
 * weighed out, and pays exactly their price. That is the default when the
 * packages cost no more per unit than the cheapest size; dearer ones (the
 * repacked "5 kg abgepackt") only on request.
 *
 * Priced in a round, or — in the carts for the next round — with the
 * group's list prices.
 */
class WholePackageWish
{
    /**
     * @var array<string, RoundPriceBook> By round or group.
     */
    private array $priceBooks = [];

    public function __construct(private Distributor $distributor) {}

    /**
     * The packages an amount comes in whole: the cheapest combination of
     * sizes bigger than a portion that holds it exactly.
     */
    public function mixFor(Round|Group $roundOrGroup, Product $product, float $quantity): ?PackageMix
    {
        if (! $product->isPortioned() || $quantity <= 0) {
            return null;
        }

        $options = $this->optionsFor($roundOrGroup, $product);
        $counts = $this->distributor->wholePackageCounts($options, (float) $product->portionSize(), $quantity);

        return $counts === null ? null : PackageMix::fromCounts($options, $counts);
    }

    /**
     * Whether whole packages are the default for the amount: when they cost
     * no more per unit than the cheapest size.
     */
    public function isSuggested(Round|Group $roundOrGroup, Product $product, float $quantity): bool
    {
        $mix = $this->mixFor($roundOrGroup, $product, $quantity);
        $cheapest = $this->cheapestOption($roundOrGroup, $product);

        return $mix !== null && $cheapest !== null && $this->perUnit($mix) <= $this->perUnit($cheapest);
    }

    /**
     * The size with the lowest price per unit that can be delivered.
     */
    public function cheapestOption(Round|Group $roundOrGroup, Product $product): ?PackageOption
    {
        $options = array_filter($this->optionsFor($roundOrGroup, $product), fn (PackageOption $option): bool => $option->available && $option->amount > 0);

        usort($options, fn (PackageOption $a, PackageOption $b): int => [$this->perUnit($a), -$a->amount] <=> [$this->perUnit($b), -$b->amount]);

        return $options[0] ?? null;
    }

    /**
     * What a cart item's whole packages are, e.g. "1 × 25 kg Sack, 1 × 5 kg
     * abgepackt".
     */
    public function describe(Round|Group $roundOrGroup, CartItem $item): ?string
    {
        return $item->wantsWholePackages()
            ? $this->mixFor($roundOrGroup, $item->product, $item->effectiveMin())?->describe()
            : null;
    }

    /**
     * Price per unit in whole cents, so packages that differ by a fraction
     * of a cent count as equally cheap.
     */
    public function perUnit(PackageOption|PackageMix $packages): int
    {
        return (int) round($packages instanceof PackageMix
            ? $packages->totalPriceCents() / max($packages->totalAmount(), 0.001)
            : $packages->pricePerUnitCents());
    }

    /**
     * E.g. "3,88 €/kg".
     */
    public function formatPerUnit(PackageOption|PackageMix $packages, Product $product): string
    {
        return number_format($this->perUnit($packages) / 100, 2, ',', '.').' €/'.$product->unitLabel();
    }

    /**
     * @return array<int, PackageOption>
     */
    private function optionsFor(Round|Group $roundOrGroup, Product $product): array
    {
        $product->loadMissing(['priceTiers', 'groupPriceTiers']);
        $key = ($roundOrGroup instanceof Round ? 'round:' : 'group:').$roundOrGroup->getKey();

        return ($this->priceBooks[$key] ??= RoundPriceBook::for($roundOrGroup))->optionsFor($product);
    }
}
