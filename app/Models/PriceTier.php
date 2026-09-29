<?php

namespace App\Models;

use Database\Factories\PriceTierFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A package size the supplier sells, with its list price — e.g. a
 * 25 kg sack. Several sizes of a product can be combined in one order.
 *
 * Usually a size is the catalog's, for everybody. A group may add sizes
 * only it can order — e.g. the 2,5 kg bags it arranged with the supplier;
 * nobody else sees them.
 */
class PriceTier extends Model
{
    /** @use HasFactory<PriceTierFactory> */
    use HasFactory;

    protected $fillable = [
        'product_id',
        'group_id',
        'label',
        'article_number',
        'package_amount',
        'min_order_packages',
        'price_cents',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'package_amount' => 'decimal:3',
            'price_cents' => 'integer',
            'min_order_packages' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn (self $tier) => $tier->logChange('added'));
        static::updated(fn (self $tier) => $tier->logChange('changed'));
        static::deleted(fn (self $tier) => $tier->logChange('removed'));
    }

    /**
     * Price changes show up in the product's activity stream — which every
     * group sees, so a group's own sizes stay out of it.
     */
    private function logChange(string $change): void
    {
        if ($this->belongsToGroup()) {
            return;
        }

        $this->product()->withTrashed()->first()?->logActivity('tier_changed', [
            'label' => $this->label,
            'change' => $change,
            'price_cents' => $this->price_cents,
        ]);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * The group the size is for, if it isn't the catalog's.
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function belongsToGroup(): bool
    {
        return $this->group_id !== null;
    }

    /**
     * The catalog's sizes and the group's own.
     */
    public function scopeVisibleTo(Builder $query, Group|int|null $group): Builder
    {
        $groupId = $group instanceof Group ? $group->getKey() : $group;

        return $query->where(fn (Builder $query): Builder => $query->whereNull('group_id')->when($groupId !== null, fn (Builder $query): Builder => $query->orWhere('group_id', $groupId)));
    }

    public function pricePerUnit(): float
    {
        if ((float) $this->package_amount === 0.0) {
            return 0.0;
        }

        return ($this->price_cents / 100) / (float) $this->package_amount;
    }

    public function formattedPricePerUnit(): string
    {
        return number_format($this->pricePerUnit(), 2, ',', '.').' € / '.$this->product?->unitLabel();
    }

    public function formattedPrice(): string
    {
        return number_format($this->price_cents / 100, 2, ',', '.').' €';
    }
}
