<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one person gets of a proposal position and pays for it.
 */
class ProposalAllocation extends Model
{
    protected $fillable = [
        'proposal_item_id',
        'user_id',
        'quantity',
        'delivered_quantity',
        'share_cents',
        'is_manual',
        'adjusted_by_user_id',
        'package_counts',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'delivered_quantity' => 'decimal:3',
            'share_cents' => 'integer',
            'is_manual' => 'boolean',
            'package_counts' => 'array',
        ];
    }

    public function proposalItem(): BelongsTo
    {
        return $this->belongsTo(ProposalItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who set the amount by hand: the lead, or the person themselves when
     * they topped up a package.
     */
    public function adjustedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by_user_id');
    }

    public function isSelfAdjusted(): bool
    {
        return $this->is_manual && $this->adjusted_by_user_id !== null && (int) $this->adjusted_by_user_id === (int) $this->user_id;
    }

    /**
     * What the person actually gets: all of it unless less arrived.
     */
    public function deliveredQuantity(): float
    {
        return $this->delivered_quantity !== null ? (float) $this->delivered_quantity : (float) $this->quantity;
    }

    /**
     * What the person misses of their share because it didn't arrive.
     */
    public function missingQuantity(): float
    {
        return max(0.0, (float) $this->quantity - $this->deliveredQuantity());
    }

    /**
     * The person's own packages ("2 × 250 g Packung", biggest first) when
     * they go to them whole, otherwise the packages the portion comes from.
     */
    public function describePackages(ProposalItem $item): string
    {
        if (blank($this->package_counts)) {
            return $item->describePackages();
        }

        return collect($this->package_counts)
            ->map(fn (int $count, int $packageId): array => [$count, $item->packages->firstWhere('id', $packageId)])
            ->sortByDesc(fn (array $entry): float => (float) $entry[1]?->package_amount)
            ->map(fn (array $entry): string => $entry[0].' × '.($entry[1]?->label ?? 'Packung'))
            ->implode(', ');
    }
}
