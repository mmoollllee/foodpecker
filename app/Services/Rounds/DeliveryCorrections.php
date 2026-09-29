<?php

namespace App\Services\Rounds;

use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Payment;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\ProposalItemPackage;
use App\Models\Round;
use App\Models\User;
use App\Services\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What actually arrived of the final order. When less comes than was
 * ordered — a missing carton, broken jars, the wrong kind that nobody
 * wants — the lead notes it per position. What is missing is taken from
 * what was left over anyway, the rest from everybody's share in
 * proportion to it; the lead can change that per person. Everybody gets
 * back what they paid for the missing goods, fees included: while they
 * haven't paid, they simply pay less.
 */
class DeliveryCorrections
{
    /**
     * @var array<int, RoundPhase>
     */
    public const PHASES = [RoundPhase::Ordering, RoundPhase::Delivery, RoundPhase::Pickup, RoundPhase::Completed];

    private const EPSILON = 0.0005;

    /**
     * @param  float  $delivered  What arrived of the position, in the product's unit.
     * @param  string|null  $note  E.g. "falsche Sorte", "kommt mit der nächsten Lieferung".
     */
    public function record(Round $round, ProposalItem $item, float $delivered, ?string $note, User $by): ProposalItem
    {
        $this->ensureCorrectable($round, $item);
        $item->loadMissing(['packages', 'allocations', 'product']);

        $ordered = $item->totalQuantity();
        $unit = $item->product?->unitLabel();

        $this->ensure($delivered >= 0 && $delivered <= $ordered + self::EPSILON, sprintf(
            'Angekommen sein können 0 bis %s.',
            CartItem::formatAmount($ordered, $unit),
        ));
        $this->ensure($item->isWholePortions($delivered), sprintf(
            'Bitte in ganzen Portionen (%s) angeben.',
            CartItem::formatAmount((float) $item->portion_size, $unit),
        ));

        $note = filled($note) ? trim($note) : null;
        $complete = abs($delivered - $ordered) < self::EPSILON;

        return DB::transaction(function () use ($round, $item, $delivered, $note, $complete, $ordered, $unit, $by): ProposalItem {
            $item->update(['delivered_quantity' => $complete ? null : round($delivered, 3), 'delivery_note' => $note]);

            // What was left over anyway covers the loss first.
            $missing = max(0.0, $ordered - $delivered - $item->overhang());
            $cuts = $this->split($item, $missing);

            foreach ($item->allocations as $allocation) {
                $cut = $cuts[(int) $allocation->user_id] ?? 0.0;
                $allocation->update(['delivered_quantity' => $cut > self::EPSILON ? round((float) $allocation->quantity - $cut, 3) : null]);
            }

            $this->syncRefunds($round);

            $complete && $note === null
                ? $round->logActivity('delivery_correction_cleared', ['product' => $item->product?->name], $by)
                : $round->logActivity('delivery_corrected', ['product' => $item->product?->name, 'delivered' => CartItem::formatAmount($delivered, $unit).' von '.CartItem::formatAmount($ordered, $unit)], $by);

            return $item->fresh(['packages', 'allocations', 'product']);
        });
    }

    /**
     * What one person actually gets of a position — when the lead decides
     * differently who does without.
     */
    public function setDeliveredFor(Round $round, ProposalItem $item, int $userId, float $delivered, User $by): ProposalItem
    {
        $this->ensureCorrectable($round, $item);
        $item->loadMissing(['packages', 'allocations', 'product']);

        /** @var ProposalAllocation|null $allocation */
        $allocation = $item->allocations->firstWhere('user_id', $userId);
        $unit = $item->product?->unitLabel();

        $this->ensure($allocation !== null && (float) $allocation->quantity > 0, 'Diese Person bekommt von der Position nichts.');
        $this->ensure($delivered >= 0 && $delivered <= (float) $allocation->quantity + self::EPSILON, sprintf(
            'Mehr als die bestellten %s geht nicht.',
            CartItem::formatAmount((float) $allocation->quantity, $unit),
        ));
        $this->ensure($item->isWholePortions($delivered), sprintf(
            'Bitte in ganzen Portionen (%s) angeben.',
            CartItem::formatAmount((float) $item->portion_size, $unit),
        ));

        $handedOut = $item->allocations
            ->reject(fn (ProposalAllocation $other): bool => $other->is($allocation))
            ->sum(fn (ProposalAllocation $other): float => $other->deliveredQuantity()) + $delivered;

        $this->ensure($handedOut <= $item->deliveredQuantity() + self::EPSILON, sprintf(
            'Es kamen nur %s an — so würde mehr ausgegeben.',
            CartItem::formatAmount($item->deliveredQuantity(), $unit),
        ));

        return DB::transaction(function () use ($round, $item, $allocation, $delivered, $by, $unit): ProposalItem {
            $allocation->update(['delivered_quantity' => abs($delivered - (float) $allocation->quantity) < self::EPSILON ? null : round($delivered, 3)]);

            $this->syncRefunds($round);

            $round->logActivity('delivery_corrected', [
                'product' => $item->product?->name,
                'delivered' => CartItem::formatAmount($delivered, $unit).' für '.$allocation->user?->fullName(),
            ], $by);

            return $item->fresh(['packages', 'allocations', 'product']);
        });
    }

    /**
     * Refunds per person for goods that didn't arrive: their price and the
     * fees on it. Shipping was paid all the same.
     *
     * @return array<int, int> user id => cents
     */
    public function refundsFor(Round $round): array
    {
        $proposal = $round->chosenProposal()->with('items.allocations')->first();

        if ($proposal === null) {
            return [];
        }

        $goods = [];

        foreach ($proposal->items as $item) {
            foreach ($item->allocations as $allocation) {
                if (($cents = $this->missingGoodsCents($allocation)) > 0) {
                    $goods[(int) $allocation->user_id] = ($goods[(int) $allocation->user_id] ?? 0) + $cents;
                }
            }
        }

        return array_map(fn (int $cents): int => $this->withFees($round, $cents), $goods);
    }

    /**
     * What one share of a position is refunded, fees included.
     */
    public function refundFor(Round $round, ProposalAllocation $allocation): int
    {
        return $this->withFees($round, $this->missingGoodsCents($allocation));
    }

    /**
     * The price of what is missing of a share.
     */
    private function missingGoodsCents(ProposalAllocation $allocation): int
    {
        $missing = $allocation->missingQuantity();

        return $missing > self::EPSILON && (float) $allocation->quantity > 0
            ? (int) round($allocation->share_cents * $missing / (float) $allocation->quantity)
            : 0;
    }

    private function withFees(Round $round, int $goodsCents): int
    {
        return $goodsCents
            + Money::percent($goodsCents, (float) $round->lead_fee_percent)
            + Money::percent($goodsCents, (float) $round->platform_fee_percent);
    }

    /**
     * Writes the refunds to the payments. A changed refund is open again.
     */
    public function syncRefunds(Round $round): void
    {
        $refunds = $this->refundsFor($round);

        foreach ($round->payments()->get() as $payment) {
            /** @var Payment $payment */
            $refund = $refunds[(int) $payment->user_id] ?? 0;

            if ($refund !== (int) $payment->refund_cents) {
                $payment->update(['refund_cents' => $refund, 'refunded_at' => null]);
            }
        }
    }

    /**
     * The lead paid a refund back — or takes that back.
     */
    public function markRefunded(Payment $payment, User $by, bool $refunded = true): Payment
    {
        $this->ensure(! $refunded || $payment->refundOwedCents() > 0, 'Hier ist keine Erstattung offen.');

        $payment->update(['refunded_at' => $refunded ? now() : null]);

        if ($refunded) {
            $payment->round->logActivity('refund_paid', ['name' => $payment->user?->fullName()], $by);
        }

        return $payment;
    }

    /**
     * Splits what is missing in proportion to the shares, in portions — or
     * in the smallest package for products that go out whole — the biggest
     * rests first.
     *
     * @return array<int, float> user id => amount less
     */
    private function split(ProposalItem $item, float $missing): array
    {
        $receivers = $item->allocations->filter(fn (ProposalAllocation $allocation): bool => (float) $allocation->quantity > 0);
        $total = (float) $receivers->sum(fn (ProposalAllocation $allocation): float => (float) $allocation->quantity);

        if ($missing <= self::EPSILON || $total <= 0) {
            return [];
        }

        $step = $item->isPortioned()
            ? (float) $item->portion_size
            : (float) ($item->packages->min(fn (ProposalItemPackage $package): float => (float) $package->package_amount) ?: 1);

        $cuts = [];
        $rests = [];

        foreach ($receivers as $allocation) {
            $userId = (int) $allocation->user_id;
            $exact = min((float) $allocation->quantity, $missing * (float) $allocation->quantity / $total);
            $cuts[$userId] = floor(($exact + self::EPSILON) / $step) * $step;
            $rests[$userId] = $exact - $cuts[$userId];
        }

        arsort($rests);
        $remaining = $missing - array_sum($cuts);

        while ($remaining > self::EPSILON) {
            $given = false;

            foreach (array_keys($rests) as $userId) {
                $room = (float) $receivers->firstWhere('user_id', $userId)->quantity - $cuts[$userId];
                $portion = min($step, $remaining, $room);

                if ($portion > self::EPSILON && $remaining > self::EPSILON) {
                    $cuts[$userId] += $portion;
                    $remaining -= $portion;
                    $given = true;
                }
            }

            if (! $given) {
                break;
            }
        }

        return $cuts;
    }

    private function ensureCorrectable(Round $round, ProposalItem $item): void
    {
        $this->ensure(in_array($round->phase, self::PHASES, true), 'Lieferdifferenzen werden eingetragen, sobald bestellt ist.');
        $this->ensure((int) $item->proposal_id === (int) $round->chosen_proposal_id && ! $item->isDropped(), 'Die Position gehört nicht zur finalen Bestellung.');
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['delivery' => $message]);
        }
    }
}
