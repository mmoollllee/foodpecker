<?php

namespace App\Filament\Forms\Components;

use App\Enums\ProductCategory;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Rounds\Schemas\CartItemForm;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Catalog\CatalogLayout;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Picks products from a catalog that looks like the one in the cart: tiles
 * by supplier and category, with a search and filters for supplier and
 * category. Every product opens its details in a modal. Like a checkbox
 * list, its state is a list of product ids — and it can save them to a
 * relationship. The descriptions show below the price, e.g. what the carts
 * for the next round hold of a product; the supplier descriptions below a
 * supplier's heading.
 */
class ProductPicker extends CheckboxList
{
    protected string $view = 'filament.forms.components.product-picker';

    /**
     * @var Collection<int, Product>|Closure|null
     */
    protected Collection|Closure|null $products = null;

    /**
     * @var array<int, string>|Closure
     */
    protected array|Closure $supplierDescriptions = [];

    /**
     * @var array<int, string>|null
     */
    protected ?array $evaluatedSupplierDescriptions = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerActions([
            fn (ProductPicker $component): Action => $component->getShowProductAction(),
        ]);
    }

    /**
     * The products to pick from, their suppliers and price tiers loaded.
     *
     * @param  Collection<int, Product>|Closure  $products
     */
    public function products(Collection|Closure $products): static
    {
        $this->products = $products;

        $this->options(fn (ProductPicker $component): array => $component->getProducts()
            ->mapWithKeys(fn (Product $product): array => [$product->id => $product->name])
            ->all());

        return $this;
    }

    /**
     * @param  array<int, string>|Closure  $descriptions  Keyed by supplier id.
     */
    public function supplierDescriptions(array|Closure $descriptions): static
    {
        $this->supplierDescriptions = $descriptions;
        $this->evaluatedSupplierDescriptions = null;

        return $this;
    }

    /**
     * Asked once per supplier, so they are worked out once.
     */
    public function getSupplierDescription(?int $supplierId): ?string
    {
        $this->evaluatedSupplierDescriptions ??= $this->evaluate($this->supplierDescriptions);

        return $supplierId === null ? null : ($this->evaluatedSupplierDescriptions[$supplierId] ?? null);
    }

    /**
     * @return Collection<int, Product>
     */
    public function getProducts(): Collection
    {
        return collect($this->evaluate($this->products) ?? []);
    }

    /**
     * @return Collection<int, array{supplier: ?Supplier, categories: Collection<string, Collection<int, Product>>}>
     */
    public function getCatalog(): Collection
    {
        return app(CatalogLayout::class)->sections($this->getProducts(), $this->isGroupedBySupplier());
    }

    /**
     * Only with more than one supplier: otherwise every product would be
     * under the same heading.
     */
    public function isGroupedBySupplier(): bool
    {
        return $this->getSuppliers()->count() > 1 && app(CatalogLayout::class)->groupsBySupplier();
    }

    /**
     * Switched in the filters; the catalog renders again.
     */
    #[ExposedLivewireMethod]
    public function groupBySupplier(bool $bySupplier): void
    {
        app(CatalogLayout::class)->groupBySupplier($bySupplier);
    }

    /**
     * The product card in a modal, to check a product without leaving the
     * picker — with a button to put it into the range or take it out.
     */
    public function getShowProductAction(): Action
    {
        return Action::make('showProduct')
            ->label('Details')
            ->icon(Heroicon::OutlinedInformationCircle)
            ->color('gray')
            ->link()
            ->size('xs')
            ->modalHeading('Produktdetails')
            ->modalWidth('2xl')
            ->modalContent(fn (array $arguments, ProductPicker $component): Htmlable => ($product = $component->getProduct($arguments))
                ? CartItemForm::renderProductCard($product->id)
                : new HtmlString('<p class="text-sm text-gray-500">Die Gruppe sieht das Produkt nicht.</p>'))
            ->modalSubmitAction(fn (array $arguments, ProductPicker $component): ?bool => $component->isDisabled() || ! $component->getProduct($arguments) ? false : null)
            ->modalSubmitActionLabel(fn (array $arguments, ProductPicker $component): string => $component->isPicked($arguments) ? 'Aus dem Sortiment nehmen' : 'Ins Sortiment')
            ->modalCancelActionLabel('Schließen')
            ->extraModalFooterActions(fn (array $arguments, ProductPicker $component): array => ($product = $component->getProduct($arguments)) ? [
                Action::make('openProductPage')
                    ->label('Produktseite')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(ProductResource::getUrl('view', ['record' => $product]))
                    ->openUrlInNewTab(),
            ] : [])
            ->action(function (array $arguments, ProductPicker $component): void {
                $product = $component->getProduct($arguments);

                if ($product === null || $component->isDisabled()) {
                    return;
                }

                $picked = collect($component->getState() ?? [])->map(fn ($id): string => (string) $id);

                $component->state($component->isPicked($arguments)
                    ? $picked->reject(fn (string $id): bool => $id === (string) $product->id)->values()->all()
                    : $picked->push((string) $product->id)->unique()->values()->all());
            });
    }

    /**
     * The product an action is about — only one the picker offers.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function getProduct(array $arguments): ?Product
    {
        return $this->getProducts()->firstWhere('id', (int) ($arguments['product'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function isPicked(array $arguments): bool
    {
        return in_array((string) ($arguments['product'] ?? ''), collect($this->getState() ?? [])->map(fn ($id): string => (string) $id)->all(), true);
    }

    /**
     * @return Collection<int, ProductCategory>
     */
    public function getCategories(): Collection
    {
        return $this->getProducts()
            ->pluck('category')
            ->filter()
            ->unique()
            ->sortBy(fn (ProductCategory $category): int => $category->sortOrder())
            ->values();
    }

    /**
     * @return Collection<int, Supplier>
     */
    public function getSuppliers(): Collection
    {
        return $this->getProducts()->pluck('supplier')->filter()->unique('id')->sortBy('name')->values();
    }

    /**
     * What the search and the filters look at, per product id.
     *
     * @return array<int, array{text: string, category: ?string, supplier: ?string}>
     */
    public function getFilterIndex(): array
    {
        return $this->getProducts()
            ->mapWithKeys(fn (Product $product): array => [$product->id => [
                'text' => mb_strtolower($product->name.' '.$product->supplier?->name.' '.$product->description),
                'category' => $product->category?->value,
                'supplier' => $product->supplier_id === null ? null : (string) $product->supplier_id,
            ]])
            ->all();
    }
}
