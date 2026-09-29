<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = [
        'round_id',
        'user_id',
        'amount_cents',
        'round_up_donation_cents',
        'status',
        'paid_cents',
        'refund_cents',
        'paid_at',
        'refunded_at',
        'notes',
    ];

    /**
     * Mirrors the column defaults, so new payments are pending right away.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'round_up_donation_cents' => 0,
        'refund_cents' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_cents' => 'integer',
            'round_up_donation_cents' => 'integer',
            'paid_cents' => 'integer',
            'refund_cents' => 'integer',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function totalCents(): int
    {
        return (int) $this->amount_cents + (int) $this->round_up_donation_cents;
    }

    /**
     * What the person owes once goods that didn't arrive are taken off.
     */
    public function dueCents(): int
    {
        return max(0, $this->totalCents() - (int) $this->refund_cents);
    }

    /**
     * What the person transferred: the amount the lead entered, or the
     * whole share when it was ticked off without one.
     */
    public function paidCents(): int
    {
        if ($this->paid_cents !== null) {
            return (int) $this->paid_cents;
        }

        return $this->status === PaymentStatus::Paid ? $this->totalCents() : 0;
    }

    /**
     * The lead ticks off what came in so far: all of it — then the payment
     * is done — or only part of it.
     *
     * @param  int|null  $cents  What was transferred in total; null for the whole amount due.
     */
    public function recordTransfer(?int $cents = null): void
    {
        $cents ??= $this->dueCents();

        $this->update([
            'paid_cents' => max(0, $cents),
            'status' => $cents >= $this->dueCents() ? PaymentStatus::Paid : PaymentStatus::Pending,
            'paid_at' => now(),
        ]);
    }

    /**
     * Nothing came in after all.
     */
    public function reopen(): void
    {
        $this->update(['paid_cents' => null, 'status' => PaymentStatus::Pending, 'paid_at' => null]);
    }

    /**
     * Still to transfer — nothing once the lead waived the payment.
     */
    public function outstandingCents(): int
    {
        return $this->status === PaymentStatus::Waived ? 0 : max(0, $this->dueCents() - $this->paidCents());
    }

    /**
     * Paid part of the share, but not all of it yet.
     */
    public function isPartiallyPaid(): bool
    {
        return $this->status === PaymentStatus::Pending && (int) $this->paid_cents > 0;
    }

    /**
     * What the lead has to pay back for goods that didn't arrive — as far
     * as the person paid for them already. Paying a bit too much is no
     * refund.
     */
    public function refundOwedCents(): int
    {
        if ($this->refunded_at !== null || (int) $this->refund_cents === 0) {
            return 0;
        }

        return min((int) $this->refund_cents, max(0, $this->paidCents() - $this->dueCents()));
    }

    /**
     * The transfer's reference, so the lead sees who paid for which round —
     * e.g. "Herbst-Bestellung 2026 – Aylin Yıldız".
     */
    public function transferReference(): string
    {
        return mb_substr(($this->round?->title ?? 'Foodpecker').' – '.($this->user?->fullName() ?? ''), 0, 140);
    }
}
