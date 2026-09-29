<?php

namespace App\Models;

use App\Concerns\HasActivities;
use App\Concerns\HasAttachments;
use App\Concerns\HasNotes;
use App\Enums\Visibility;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasActivities, HasAttachments, HasFactory, HasNotes;

    protected $fillable = [
        'group_id',
        'created_by_user_id',
        'name',
        'slug',
        'visibility',
        'website',
        'contact_email',
        'contact_phone',
        'address',
        'shipping_notes',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'visibility' => Visibility::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m): void {
            if (blank($m->slug)) {
                $m->slug = Str::slug($m->name).'-'.Str::lower(Str::random(4));
            }
        });

        static::created(fn (self $supplier) => $supplier->logActivity('created', ['title' => $supplier->name]));

        static::updated(function (self $supplier): void {
            $fields = array_keys(Arr::except($supplier->getChanges(), ['updated_at']));

            if ($fields !== []) {
                $supplier->logActivity('updated', ['fields' => $fields]);
            }
        });

        // Products of a private supplier can't stay public.
        static::updated(function (self $supplier): void {
            if ($supplier->wasChanged('visibility') && ! $supplier->isPublic()) {
                $supplier->products()
                    ->where('visibility', Visibility::Public->value)
                    ->update(['visibility' => Visibility::Private->value]);
            }
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * What each group has with this supplier — customer number, pickup.
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(SupplierAccount::class);
    }

    /**
     * The group's account with this supplier, if it has one.
     */
    public function accountFor(?Group $group): ?SupplierAccount
    {
        if ($group === null) {
            return null;
        }

        return $this->relationLoaded('accounts')
            ? $this->accounts->firstWhere('group_id', $group->id)
            : $this->accounts()->where('group_id', $group->id)->first();
    }

    public function isPublic(): bool
    {
        return $this->visibility === Visibility::Public;
    }

    /**
     * The phone number as a link that starts a call, like the members' numbers.
     */
    public function telephoneUri(): ?string
    {
        $number = preg_replace('/(?!^\+)[^\d]/', '', trim((string) $this->contact_phone));

        return filled($number) ? 'tel:'.$number : null;
    }

    /**
     * Whether another group has products for this supplier — then it
     * must stay public.
     */
    public function isUsedByOtherGroups(): bool
    {
        return $this->products()
            ->withTrashed()
            ->where(function (Builder $query): void {
                $query->whereNull('group_id')->orWhere('group_id', '!=', $this->group_id);
            })
            ->exists();
    }

    public function scopeVisibleTo(Builder $query, ?Group $group): Builder
    {
        return $query->where(function (Builder $q) use ($group): void {
            $q->where('visibility', Visibility::Public);
            if ($group) {
                $q->orWhere('group_id', $group->id);
            }
        });
    }
}
