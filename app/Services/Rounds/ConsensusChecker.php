<?php

namespace App\Services\Rounds;

use App\Enums\ProposalStatus;
use App\Enums\VoteValue;
use App\Models\OrderProposal;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\ProposalVote;

/**
 * Evaluates the consensus rule of a proposal:
 *
 *   - Only stakeholders count: the people who ordered the product — also
 *     when the proposal gives them nothing. Others may vote, but can't
 *     block an item they didn't order.
 *   - An item is approved when every stakeholder voted thumbs up.
 *   - A vote counts for every proposal of the round that gives the person
 *     the same share costing at most 2 % more — also for later versions — so
 *     only changed shares need a new vote (VoteBook).
 *   - A proposal is unanimous when every item is approved and no excluded
 *     participant is still part of it.
 */
class ConsensusChecker
{
    public function evaluate(OrderProposal $proposal): ProposalConsensus
    {
        $proposal->loadMissing(['items.allocations', 'items.votes', 'items.packages', 'round.participants']);

        $excludedIds = $proposal->round->participants
            ->where('removed', true)
            ->map(fn ($participant): int => (int) $participant->user_id)
            ->all();

        $book = $this->voteBookFor($proposal);
        $items = [];
        $excludedStakeholderIds = [];

        foreach ($proposal->items as $item) {
            $items[$item->id] = $this->evaluateItem($item, $excludedIds, $book);

            foreach (array_intersect($item->receiverIds()->all(), $excludedIds) as $userId) {
                $excludedStakeholderIds[] = $userId;
            }
        }

        return new ProposalConsensus($items, array_values(array_unique($excludedStakeholderIds)));
    }

    /**
     * @param  array<int, int>  $excludedIds  Excluded participants — they don't decide anymore.
     * @param  VoteBook|null  $book  Votes from other proposals of the round that may carry over.
     */
    public function evaluateItem(ProposalItem $item, array $excludedIds = [], ?VoteBook $book = null): ItemConsensus
    {
        $item->loadMissing(['allocations', 'votes']);

        $stakeholderIds = array_values(array_diff($item->stakeholderIds()->all(), $excludedIds));
        $approvedBy = [];
        $rejectedBy = [];
        $carriedOver = [];

        foreach ($item->votes as $vote) {
            /** @var ProposalVote $vote */
            $voterId = (int) $vote->user_id;

            if (! in_array($voterId, $stakeholderIds, true)) {
                continue;
            }

            if ($vote->value === VoteValue::Up) {
                $approvedBy[] = $voterId;
            } else {
                $rejectedBy[$voterId] = $vote->reason;
            }
        }

        foreach ($item->allocations as $allocation) {
            /** @var ProposalAllocation $allocation */
            $userId = (int) $allocation->user_id;

            if ($book === null
                || ! in_array($userId, $stakeholderIds, true)
                || in_array($userId, $approvedBy, true)
                || array_key_exists($userId, $rejectedBy)
                || ($vote = $book->carriedOverVote($item, $allocation)) === null) {
                continue;
            }

            if ($vote['value'] === VoteValue::Up) {
                $approvedBy[] = $userId;
            } else {
                $rejectedBy[$userId] = $vote['reason'];
            }

            $carriedOver[$userId] = $vote['proposal_id'];
        }

        $pendingIds = array_values(array_diff($stakeholderIds, $approvedBy, array_keys($rejectedBy)));

        return new ItemConsensus(
            itemId: $item->id,
            stakeholderIds: $stakeholderIds,
            approvedBy: $approvedBy,
            rejectedBy: $rejectedBy,
            pendingIds: $pendingIds,
            carriedOverFrom: $carriedOver,
        );
    }

    /**
     * Every vote of the round — from the round's proposals as the page
     * loaded them, or fresh from the database.
     */
    private function voteBookFor(OrderProposal $proposal): VoteBook
    {
        $round = $proposal->round;

        $proposals = $round->relationLoaded('proposals')
            && $round->proposals->every(fn (OrderProposal $candidate): bool => $candidate->relationLoaded('items'))
            ? $round->proposals
            : $round->proposals()
                ->where('status', '!=', ProposalStatus::Draft->value)
                ->with(['items.allocations', 'items.votes', 'items.packages'])
                ->get();

        return VoteBook::fromProposals($proposals);
    }
}
