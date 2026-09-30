<?php

namespace App\Services\Catalog;

use App\Models\CartItem;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Collection;

/**
 * How a catalog lists its products — the cart's and the one a round's range
 * is picked from: by category and name, and first by supplier unless
 * somebody switched that off. The cart lists its items by supplier, too.
 * The choice holds for the whole session.
 */
class CatalogLayout
{
    public const BY_SUPPLIER_SESSION_KEY = 'catalog.by_supplier';

    public function groupsBySupplier(): bool
    {
        return (bool) session(self::BY_SUPPLIER_SESSION_KEY, true);
    }

    public function groupBySupplier(bool $bySupplier): void
    {
        session()->put(self::BY_SUPPLIER_SESSION_KEY, $bySupplier);
    }

    /**
     * The sections of a catalog: one per supplier — by name, products
     * without one last — or a single one without a supplier, none without
     * products. Each holds the products by category.
     *
     * @param  Collection<int, Product>  $products  With their suppliers loaded.
     * @return Collection<int, array{supplier: ?Supplier, categories: Collection<string, Collection<int, Product>>}>
     */
    public function sections(Collection $products, bool $bySupplier): Collection
    {
        $sorted = $products->sortBy(fn (Product $product): string => $product->catalogSortKey());

        $sections = $bySupplier
            ? $sorted
                ->groupBy(fn (Product $product): int => (int) $product->supplier_id)
                ->sortBy(fn (Collection $products): array => [
                    $products->first()->supplier === null ? 1 : 0,
                    mb_strtolower($products->first()->supplier?->name ?? ''),
                ])
            : collect($sorted->isEmpty() ? [] : [$sorted]);

        return $sections
            ->map(fn (Collection $products): array => [
                'supplier' => $bySupplier ? $products->first()->supplier : null,
                'categories' => $products->groupBy(fn (Product $product): string => $product->categoryLabel()),
            ])
            ->values();
    }

    /**
     * Cart items by the supplier of their product, in their order — the
     * suppliers by name. A single section without a supplier when they are
     * not grouped or all come from the same supplier.
     *
     * @param  Collection<int, CartItem>  $items  With their products' suppliers loaded.
     * @return Collection<int, array{supplier: ?Supplier, items: Collection<int, CartItem>}>
     */
    public function itemSections(Collection $items, bool $bySupplier): Collection
    {
        $bySuppliers = $items->groupBy(fn (CartItem $item): int => (int) $item->product?->supplier_id);

        if (! $bySupplier || $bySuppliers->count() < 2) {
            return collect($items->isEmpty() ? [] : [['supplier' => null, 'items' => $items->values()]]);
        }

        return $bySuppliers
            ->sortBy(fn (Collection $items): array => [
                $items->first()->product?->supplier === null ? 1 : 0,
                mb_strtolower($items->first()->product?->supplier?->name ?? ''),
            ])
            ->map(fn (Collection $items): array => [
                'supplier' => $items->first()->product?->supplier,
                'items' => $items->values(),
            ])
            ->values();
    }
}
