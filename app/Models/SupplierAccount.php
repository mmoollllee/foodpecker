<?php

namespace App\Models;

use Database\Factories\SupplierAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a group has with a supplier: its customer number there and whether
 * it picks the goods up itself. A shared supplier has one per group.
 */
class SupplierAccount extends Model
{
    /** @use HasFactory<SupplierAccountFactory> */
    use HasFactory;

    protected $fillable = [
        'group_id',
        'supplier_id',
        'customer_number',
        'self_pickup',
    ];

    protected function casts(): array
    {
        return [
            'self_pickup' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
