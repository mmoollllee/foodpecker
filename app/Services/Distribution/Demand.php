<?php

namespace App\Services\Distribution;

use App\Models\CartItem;

/**
 * What one person wants of a product: an exact amount or a range, maybe a
 * preferred pack size — or the amount the proposer set by hand.
 */
final readonly class Demand
{
    /**
     * @param  int|null  $preferredTierId  The pack size, for products that go out in whole packages anyway.
     * @param  bool  $adjustable  Whether the round's tolerance may move an exact wish so packages fit.
     * @param  bool  $wholePackages  An exact amount of a product that is weighed out comes in unopened packages.
     */
    public function __construct(
        public int $userId,
        public float $min,
        public float $max,
        public ?int $preferredTierId = null,
        public ?float $manualQuantity = null,
        public bool $adjustable = true,
        public bool $wholePackages = false,
    ) {}

    public static function fromCartItem(CartItem $item, ?float $manualQuantity = null): self
    {
        return new self(
            userId: (int) $item->user_id,
            min: $item->effectiveMin(),
            max: $item->effectiveMax(),
            preferredTierId: $item->preferred_price_tier_id !== null ? (int) $item->preferred_price_tier_id : null,
            manualQuantity: $manualQuantity,
            adjustable: ! $item->exact_only,
            wholePackages: (bool) $item->whole_packages,
        );
    }

    public function isManual(): bool
    {
        return $this->manualQuantity !== null;
    }

    /**
     * The least the person gets: the amount set by hand or the minimum wish.
     */
    public function wantedMin(): float
    {
        return $this->manualQuantity ?? $this->min;
    }

    public function wantedMax(): float
    {
        return $this->manualQuantity ?? $this->max;
    }

    public function isExact(): bool
    {
        return abs($this->max - $this->min) < 0.0005;
    }

    /**
     * Whether the round's tolerance may move the wish: an exact amount that
     * is neither set by hand nor meant exactly.
     */
    public function movesWithin(float $tolerance): bool
    {
        return $tolerance > 0 && ! $this->isManual() && $this->adjustable && $this->isExact() && $this->max > 0;
    }

    /**
     * The least and the most the person may get with the round's tolerance.
     *
     * @return array{0: float, 1: float}
     */
    public function rangeWithin(float $tolerance): array
    {
        return $this->movesWithin($tolerance)
            ? [$this->min * (1 - $tolerance), $this->max * (1 + $tolerance)]
            : [$this->wantedMin(), $this->wantedMax()];
    }

    /**
     * Whether whole packages of a size can meet the wish: some number of
     * them lies within what the person wants — a 2 kg bag never meets
     * "0,25 to 0,5 kg".
     */
    public function isMetBy(float $packageAmount, float $tolerance = 0.0): bool
    {
        if ($packageAmount <= 0) {
            return false;
        }

        [$min, $max] = $this->rangeWithin($tolerance);
        $count = max(1, (int) ceil(($min - 0.0005) / $packageAmount));

        return $count * $packageAmount <= $max + 0.0005;
    }

    /**
     * The same wish, but the round's tolerance leaves it alone.
     */
    public function fixed(): self
    {
        return new self($this->userId, $this->min, $this->max, $this->preferredTierId, $this->manualQuantity, false, $this->wholePackages);
    }
}
