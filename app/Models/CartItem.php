<?php

namespace App\Models;

use App\Enums\ProductUnit;
use App\Enums\QuantityMode;
use Database\Factories\CartItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A wish in somebody's cart — for the round that is shopping, or, without a
 * round, for the next one: that round takes it over when it starts.
 */
class CartItem extends Model
{
    /** @use HasFactory<CartItemFactory> */
    use HasFactory;

    protected $fillable = [
        'group_id',
        'round_id',
        'user_id',
        'product_id',
        'preferred_price_tier_id',
        'quantity_mode',
        'exact_quantity',
        'min_quantity',
        'max_quantity',
        'exact_only',
        'whole_packages',
        'notes',
        'carried_over_at',
        'returned_from_round_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity_mode' => QuantityMode::class,
            'exact_quantity' => 'decimal:3',
            'min_quantity' => 'decimal:3',
            'max_quantity' => 'decimal:3',
            'exact_only' => 'boolean',
            'whole_packages' => 'boolean',
            'carried_over_at' => 'datetime',
        ];
    }

    /**
     * An item in a round belongs to the round's group.
     */
    protected static function booted(): void
    {
        static::creating(function (self $item): void {
            if ($item->group_id === null && $item->round_id !== null) {
                $item->group_id = Round::query()->whereKey($item->round_id)->value('group_id');
            }
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    /**
     * The round a wish for the next round came back from — cancelled, or it
     * didn't order the product for this person.
     */
    public function returnedFrom(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'returned_from_round_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function preferredTier(): BelongsTo
    {
        return $this->belongsTo(PriceTier::class, 'preferred_price_tier_id');
    }

    /**
     * Items without a round, waiting for the next one.
     */
    public function scopeForNextRound(Builder $query): Builder
    {
        return $query->whereNull('round_id');
    }

    public function isForNextRound(): bool
    {
        return $this->round_id === null;
    }

    /**
     * Taken over from what its owner had in the cart for the next round, and
     * not looked at since.
     */
    public function isCarriedOver(): bool
    {
        return $this->round_id !== null && $this->carried_over_at !== null;
    }

    /**
     * The wish as `CartService` takes it — to move it into a round or back.
     *
     * @return array{product_id: int, quantity_mode: QuantityMode, exact_quantity: float|null, min_quantity: float|null, max_quantity: float|null, preferred_price_tier_id: int|null, whole_packages: bool, exact_only: bool, notes: string|null}
     */
    public function wish(): array
    {
        return [
            'product_id' => (int) $this->product_id,
            'quantity_mode' => $this->quantity_mode,
            'exact_quantity' => $this->exact_quantity !== null ? (float) $this->exact_quantity : null,
            'min_quantity' => $this->min_quantity !== null ? (float) $this->min_quantity : null,
            'max_quantity' => $this->max_quantity !== null ? (float) $this->max_quantity : null,
            'preferred_price_tier_id' => $this->preferred_price_tier_id !== null ? (int) $this->preferred_price_tier_id : null,
            'whole_packages' => (bool) $this->whole_packages,
            'exact_only' => (bool) $this->exact_only,
            'notes' => $this->notes,
        ];
    }

    public function effectiveMin(): float
    {
        return (float) ($this->quantity_mode === QuantityMode::Exact
            ? $this->exact_quantity
            : $this->min_quantity);
    }

    public function effectiveMax(): float
    {
        return (float) ($this->quantity_mode === QuantityMode::Exact
            ? $this->exact_quantity
            : $this->max_quantity);
    }

    /**
     * Whole packages of a product that is otherwise weighed out: the
     * person gets them unopened (`WholePackageWish` knows which).
     */
    public function wantsWholePackages(): bool
    {
        return $this->quantity_mode === QuantityMode::Exact
            && $this->whole_packages
            && $this->product?->isPortioned() === true;
    }

    public function summary(): string
    {
        $unit = $this->product?->unitLabel() ?? '';

        if ($this->quantity_mode === QuantityMode::Exact) {
            return static::formatAmount((float) $this->exact_quantity, $unit).match (true) {
                $this->wantsWholePackages() => ' · ganz',
                $this->exact_only => ' · genau',
                default => '',
            };
        }

        return static::formatQuantity((float) $this->min_quantity).'–'.static::formatAmount((float) $this->max_quantity, $unit);
    }

    /**
     * German number format without superfluous decimals ("2,5" instead of "2,50").
     */
    public static function formatQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', '.'), '0'), ',');
    }

    /**
     * A quantity for an input field: decimal comma, no thousands separator
     * ("2500", "1,25") — so it reads back as the same number.
     */
    public static function toInputString(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', ''), '0'), ',');
    }

    /**
     * A quantity with its unit, e.g. "0,5 kg", "1 Packung" or "3 Packungen".
     */
    public static function formatAmount(float $quantity, ?string $unit): string
    {
        $label = ProductUnit::tryFromShortLabel($unit ?? '')?->labelFor($quantity) ?? $unit;

        return trim(static::formatQuantity($quantity).' '.$label);
    }

    /**
     * From one quantity to another with the unit, e.g. "2–3 Packungen" — or
     * just one quantity when both are the same.
     */
    public static function formatRange(float $min, float $max, ?string $unit): string
    {
        return abs($max - $min) < 0.0005
            ? static::formatAmount($min, $unit)
            : static::formatQuantity($min).'–'.static::formatAmount($max, $unit);
    }
}
