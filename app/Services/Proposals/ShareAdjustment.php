<?php

namespace App\Services\Proposals;

use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\ProposalItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * While the lead prepares the order, everybody may change their own share
 * of a position in the lead's draft — take the rest of a sack, or give
 * back what doesn't fit — but only if the packages add up better
 * afterwards, never worse. The amount then counts as set by hand, by the
 * person themselves, and they can always take it back.
 */
class ShareAdjustment
{
    private const EPSILON = 0.001;

    public function __construct(private ProposalBuilder $builder) {}

    /**
     * How far a position is off whole packages: what is left over or
     * handed out beyond them.
     */
    public function misfit(ProposalItem $item): float
    {
        return $item->overhang() + $item->shortfall();
    }

    public function canAdjust(ProposalItem $item, User $user): bool
    {
        return $this->problemWith($item, $user) === null;
    }

    /**
     * @param  float  $quantity  The person's new share, in the product's unit.
     */
    public function adjust(ProposalItem $item, User $user, float $quantity): ProposalItem
    {
        $this->ensure($this->problemWith($item, $user));

        $item->loadMissing(['packages', 'allocations', 'product']);
        $before = $this->misfit($item);
        $current = (float) ($item->allocations->firstWhere('user_id', $user->id)?->quantity ?? 0);

        $this->ensure(abs($quantity - $current) < self::EPSILON ? 'Das ist schon deine Menge.' : null);
        $this->ensure($before < self::EPSILON ? 'Die Gebinde gehen schon auf — hier gibt es nichts aufzufüllen.' : null);

        return DB::transaction(function () use ($item, $user, $quantity, $before): ProposalItem {
            $adjusted = $this->builder->setAllocation($item, $user->id, $quantity, $user);
            // Nothing left to order is nothing left over.
            $after = $adjusted->exists ? $this->misfit($adjusted) : 0.0;

            $this->ensure($after >= $before - self::EPSILON ? sprintf(
                'So gehen die Gebinde nicht besser auf — es fehlen oder bleiben dann %s statt %s.',
                CartItem::formatAmount($after, $item->product?->unitLabel()),
                CartItem::formatAmount($before, $item->product?->unitLabel()),
            ) : null);

            $item->proposal->round->logActivity('share_adjusted', [
                'name' => $user->fullName(),
                'product' => $item->product?->name,
                'quantity' => CartItem::formatAmount($quantity, $item->product?->unitLabel()),
            ], $user);

            return $adjusted;
        });
    }

    /**
     * Takes back what the person changed themselves — always possible.
     */
    public function withdraw(ProposalItem $item, User $user): ProposalItem
    {
        $this->ensure($this->problemWith($item, $user));

        $allocation = $item->allocations()->where('user_id', $user->id)->first();
        $this->ensure($allocation?->isSelfAdjusted() ? null : 'Du hast hier nichts selbst angepasst.');

        return DB::transaction(function () use ($item, $user): ProposalItem {
            $adjusted = $this->builder->setAllocation($item, $user->id, null, $user);

            $item->proposal->round->logActivity('share_adjustment_withdrawn', [
                'name' => $user->fullName(),
                'product' => $item->product?->name,
            ], $user);

            return $adjusted;
        });
    }

    /**
     * Why the person can't change their share here, if they can't.
     */
    private function problemWith(ProposalItem $item, User $user): ?string
    {
        $proposal = $item->proposal;
        $round = $proposal->round;

        return match (true) {
            $round->phase !== RoundPhase::Negotiating => 'Die eigene Menge lässt sich nur in der Anpassungsphase ändern.',
            ! $proposal->isDraft() || ! $round->leadDraft()?->is($proposal) => 'Angepasst wird nur der Bestellvorschlag, den der Lead vorbereitet.',
            ! $round->group->hasMember($user) || $round->isExcluded($user) => 'Nur Teilnehmer der Runde können ihre Menge anpassen.',
            $item->isDropped() => 'Die Position ist gestrichen.',
            default => null,
        };
    }

    private function ensure(?string $problem): void
    {
        if ($problem !== null) {
            throw ValidationException::withMessages(['share' => $problem]);
        }
    }
}
