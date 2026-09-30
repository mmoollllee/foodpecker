<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Rounds\RoundResource;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Services\Estimates\PriceEstimator;
use App\Services\Estimates\ProductEstimate;
use App\Services\Estimates\RoundEstimate;
use App\Services\Money\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/**
 * What the carts hold for the group's next round, by supplier: everybody
 * sees what the others need, and whoever starts rounds sees when one pays
 * off — and starts it with that selection.
 */
class NextRound extends Page
{
    protected string $view = 'filament.pages.next-round';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedForward;

    protected static ?string $navigationLabel = 'Nächste Runde';

    protected static string|\UnitEnum|null $navigationGroup = 'Bestellungen';

    protected static ?int $navigationSort = 3;

    /**
     * @var Collection<int, CartItem>|null
     */
    protected ?Collection $nextRoundItems = null;

    protected ?RoundEstimate $nextRoundEstimate = null;

    public function getTitle(): string|Htmlable
    {
        return 'Nächste Runde';
    }

    public function getSubheading(): ?string
    {
        $items = $this->items();

        if ($items->isEmpty()) {
            return 'Noch liegt nichts in den Warenkörben für die nächste Runde.';
        }

        $people = $items->pluck('user_id')->unique()->count();

        return sprintf(
            'In den Warenkörben: %s · %s · ≈ %s Warenwert',
            $people === 1 ? '1 Person' : $people.' Personen',
            $items->count() === 1 ? '1 Artikel' : $items->count().' Artikel',
            Money::format($this->estimate()->goodsCents()),
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toCart')
                ->label('Zum Warenkorb')
                ->icon(Heroicon::OutlinedShoppingBag)
                ->color('gray')
                ->url(fn (): string => MyCart::getUrl()),
            Action::make('createRound')
                ->label('Runde damit anlegen')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => auth()->user()?->can('create', Round::class) && $this->currentGroup()->nextRoundItems()->exists())
                ->url(fn (): string => RoundResource::getUrl('create', ['aus_warenkoerben' => 1])),
        ];
    }

    public function getViewData(): array
    {
        return [
            'running' => $this->currentGroup()->runningRound(),
            'runningUrl' => fn (Round $round): string => RoundResource::getUrl('view', ['record' => $round]),
            'suppliers' => $this->bySupplier($this->items(), $this->estimate()),
        ];
    }

    /**
     * @return Collection<int, CartItem>
     */
    private function items(): Collection
    {
        return $this->nextRoundItems ??= $this->currentGroup()->nextRoundItems()
            ->with(['user', 'product.supplier'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    private function estimate(): RoundEstimate
    {
        return $this->nextRoundEstimate ??= app(PriceEstimator::class)->estimateNextRound($this->currentGroup());
    }

    /**
     * Per supplier the products, their wishes and the estimate — suppliers
     * and products by name.
     *
     * @param  Collection<int, CartItem>  $items
     * @return Collection<int, array{name: string, people: int, goods_cents: int, products: Collection<int, array{product: Product|null, items: Collection<int, CartItem>, estimate: ProductEstimate|null}>}>
     */
    private function bySupplier(Collection $items, RoundEstimate $estimate): Collection
    {
        return $items
            ->groupBy(fn (CartItem $item): int => (int) $item->product?->supplier_id)
            ->map(function (Collection $supplierItems) use ($estimate): array {
                $products = $supplierItems
                    ->groupBy('product_id')
                    ->map(fn (Collection $productItems, int $productId): array => [
                        'product' => $productItems->first()->product,
                        'items' => $productItems,
                        'estimate' => $estimate->forProduct($productId),
                    ])
                    ->sortBy(fn (array $entry): string => (string) $entry['product']?->name)
                    ->values();

                return [
                    'name' => $supplierItems->first()->product?->supplier?->name ?? '—',
                    'people' => $supplierItems->pluck('user_id')->unique()->count(),
                    'goods_cents' => (int) $products->sum(fn (array $entry): int => $entry['estimate']?->distribution->totalPriceCents() ?? 0),
                    'products' => $products,
                ];
            })
            ->sortBy('name')
            ->values();
    }

    private function currentGroup(): Group
    {
        /** @var Group $group */
        $group = Filament::getTenant();

        return $group;
    }
}
