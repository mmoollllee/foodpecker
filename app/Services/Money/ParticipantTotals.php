<?php

namespace App\Services\Money;

class ParticipantTotals
{
    public function __construct(
        public readonly int $userId,
        public readonly int $goodsCents,
        public readonly int $shippingShareCents,
        public readonly int $leadFeeCents,
        public readonly int $platformFeeCents,
        public readonly int $roundUpDonationCents = 0,
        public readonly int $creditShareCents = 0,
    ) {}

    /**
     * Goods, shipping and fees, less what suppliers credit.
     */
    public function subtotalCents(): int
    {
        return max(0, $this->goodsCents + $this->shippingShareCents - $this->creditShareCents + $this->leadFeeCents + $this->platformFeeCents);
    }

    public function totalCents(): int
    {
        return $this->subtotalCents() + $this->roundUpDonationCents;
    }
}
