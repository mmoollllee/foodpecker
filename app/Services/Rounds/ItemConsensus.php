<?php

namespace App\Services\Rounds;

use App\Enums\VoteValue;

/**
 * Voting state of a single proposal item.
 */
final readonly class ItemConsensus
{
    /**
     * @param  array<int, int>  $stakeholderIds  Users who ordered the product and weren't excluded.
     * @param  array<int, int>  $approvedBy  Stakeholders who voted thumbs up.
     * @param  array<int, string|null>  $rejectedBy  Stakeholders who voted thumbs down, keyed by user id, with their reason.
     * @param  array<int, int>  $pendingIds  Stakeholders who have not voted yet.
     * @param  array<int, int>  $carriedOverFrom  Stakeholders whose vote on the same share in another proposal counts here, with that proposal's id.
     */
    public function __construct(
        public int $itemId,
        public array $stakeholderIds,
        public array $approvedBy,
        public array $rejectedBy,
        public array $pendingIds,
        public array $carriedOverFrom = [],
    ) {}

    public function isApproved(): bool
    {
        return $this->stakeholderIds !== []
            && $this->rejectedBy === []
            && $this->pendingIds === [];
    }

    public function isStakeholder(int $userId): bool
    {
        return in_array($userId, $this->stakeholderIds, true);
    }

    /**
     * The person's vote as it counts: given here or carried over.
     */
    public function voteOf(int $userId): ?VoteValue
    {
        return match (true) {
            in_array($userId, $this->approvedBy, true) => VoteValue::Up,
            array_key_exists($userId, $this->rejectedBy) => VoteValue::Down,
            default => null,
        };
    }

    /**
     * Whether the person's vote comes from another proposal with the same share.
     */
    public function isCarriedOver(int $userId): bool
    {
        return array_key_exists($userId, $this->carriedOverFrom);
    }
}
