<?php

namespace App\Services\Groups;

use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Package sizes a group arranged with a supplier — e.g. the 2,5 kg bags a
 * wholesaler repacks for a coop. They are the group's alone: only it sees
 * and orders them, next to the catalog's sizes, which stay the same for
 * everybody. Owners and moderators look after them, also for products
 * another group maintains.
 */
class GroupPackages
{
    /**
     * @return Collection<int, PriceTier>
     */
    public function for(Product $product, Group $group): Collection
    {
        return $product->groupPriceTiers()->where('group_id', $group->id)->get();
    }

    /**
     * Saves the group's own sizes of a product as given: changed ones,
     * new ones, and those left out are removed. Orders keep what they
     * ordered of a removed size.
     *
     * @param  array<int|string, array{id?: int|string|null, label?: ?string, package_amount?: mixed, price_cents?: mixed, article_number?: ?string, min_order_packages?: mixed}>  $packages
     */
    public function save(Product $product, Group $group, User $by, array $packages): void
    {
        $this->ensure($by->canInGroup($group, 'product:packages'), 'Eigene Gebinde pflegen Owner und Moderatoren der Gruppe.');
        $this->ensure(Product::visibleTo($group)->whereKey($product->id)->exists(), 'Dieses Produkt gibt es für eure Gruppe nicht.');

        foreach ($packages as $package) {
            $this->ensure(filled($package['label'] ?? null), 'Bitte jedes Gebinde benennen, z. B. „2,5 kg abgepackt“.');
            $this->ensure((float) ($package['package_amount'] ?? 0) > 0, 'Der Inhalt eines Gebindes muss größer als 0 sein.');
            $this->ensure((int) ($package['price_cents'] ?? -1) >= 0, 'Bitte für jedes Gebinde einen Preis angeben.');
        }

        DB::transaction(function () use ($product, $group, $packages): void {
            $existing = $this->for($product, $group)->keyBy('id');
            $sortAfter = (int) $product->priceTiers()->max('sort_order');
            $kept = [];

            foreach (array_values($packages) as $index => $package) {
                $attributes = [
                    'label' => trim((string) $package['label']),
                    'package_amount' => (float) $package['package_amount'],
                    'price_cents' => (int) $package['price_cents'],
                    'article_number' => filled($package['article_number'] ?? null) ? trim((string) $package['article_number']) : null,
                    'min_order_packages' => max(1, (int) ($package['min_order_packages'] ?? 1)),
                    'sort_order' => $sortAfter + $index + 1,
                ];

                // Only the group's own sizes of this product can be changed — whatever id the form sends.
                $tier = $existing->get((int) ($package['id'] ?? 0));
                $tier?->update($attributes);
                $tier ??= $product->groupPriceTiers()->create([...$attributes, 'group_id' => $group->id]);
                $kept[] = $tier->id;
            }

            $existing->except($kept)->each->delete();
        });

        $product->unsetRelation('groupPriceTiers');
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['packages' => $message]);
        }
    }
}
