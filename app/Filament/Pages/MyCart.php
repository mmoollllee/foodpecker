<?php

namespace App\Filament\Pages;

use App\Enums\ProductCategory;
use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Filament\Resources\Rounds\RoundResource;
use App\Filament\Resources\Rounds\Schemas\CartItemForm;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Models\User;
use App\Services\Catalog\CatalogLayout;
use App\Services\Estimates\PriceEstimator;
use App\Services\Estimates\RoundEstimate;
use App\Services\Rounds\CartService;
use App\Services\Rounds\NextRoundItems;
use App\Services\Rounds\OrderHistory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

/**
 * The own cart — one for everything: what somebody wants in the round the
 * group is running, and what waits for the next round because no round is
 * shopping, the round doesn't sell it or the person can't take part.
 * `CartService::put()` decides where a wish goes; the round's part stays
 * visible once shopping is over.
 */
class MyCart extends Page implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected string $view = 'filament.pages.my-cart';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $navigationLabel = 'Mein Warenkorb';

    protected static string|\UnitEnum|null $navigationGroup = 'Bestellungen';

    protected static ?int $navigationSort = 2;

    /**
     * Filters of the product overview.
     */
    #[Url]
    public string $search = '';

    #[Url]
    public ?string $category = null;

    #[Url]
    public ?int $supplier = null;

    /**
     * Whether the cart and the product overview are grouped by supplier —
     * remembered for the session, like in the picker of a round's range.
     */
    public bool $bySupplier = true;

    protected ?Round $runningRound = null;

    protected bool $hasResolvedRunningRound = false;

    protected ?RoundEstimate $nextRoundEstimate = null;

    /**
     * The products the add form can't offer again.
     *
     * @var array<int, int>|null
     */
    protected ?array $takenProductIds = null;

    /**
     * Where a wish for a product (or an item being changed) goes — asked
     * many times while a form renders.
     *
     * @var array<string, Round|Group>
     */
    protected array $destinations = [];

    public function mount(): void
    {
        $this->bySupplier = app(CatalogLayout::class)->groupsBySupplier();
    }

    public function updatedBySupplier(bool $bySupplier): void
    {
        app(CatalogLayout::class)->groupBySupplier($bySupplier);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Mein Warenkorb';
    }

    public function getSubheading(): ?string
    {
        $round = $this->getRunningRound();

        if ($round === null) {
            return null;
        }

        return collect([
            "Für „{$round->title}“",
            'Lead: '.($round->lead?->fullName() ?? '—'),
            $round->phase === RoundPhase::Shopping
                ? ($round->shopping_deadline ? 'Einkauf bis '.$round->shopping_deadline->format('d.m.Y') : null)
                : 'Phase: '.$round->phase->getLabel(),
        ])->filter()->implode(' · ');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openRound')
                ->label('Zur Runde')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->visible(fn (): bool => $this->getRunningRound() !== null)
                ->url(fn (): ?string => ($round = $this->getRunningRound()) ? RoundResource::getUrl('view', ['record' => $round]) : null),
        ];
    }

    /**
     * Any product of the group, any time: it goes into the round that is
     * shopping when the round sells it and you take part — otherwise into
     * the cart for the next round.
     */
    public function addItemAction(): Action
    {
        return Action::make('addItem')
            ->label('Produkt hinzufügen')
            ->icon(Heroicon::Plus)
            ->color('gray')
            ->size('sm')
            ->modalHeading('In den Warenkorb')
            ->modalDescription('Alle in der Gruppe sehen, was du in den Korb legst.')
            ->modalSubmitActionLabel('In den Warenkorb')
            ->fillForm(fn (array $arguments): array => [
                'product_id' => $arguments['product'] ?? null,
                'quantity_mode' => QuantityMode::Exact->value,
                'exact_quantity' => $arguments['quantity'] ?? null,
            ])
            ->schema(fn (): array => [
                CartItemForm::productSelect(
                    fn (): array => $this->groupedProductOptions(Product::visibleTo($this->currentGroup())->get()),
                    fn (Get $get): ?string => $this->productHint((int) $get('product_id')),
                    fn (?Get $get = null): Round|Group => $this->destinationFor($get ? (int) $get('product_id') : 0),
                    // Asked for every option.
                    fn (): array => $this->takenProductIds ??= $this->productIdsInCart(),
                ),
                CartItemForm::productCard(),
                ...CartItemForm::quantityFields(fn (?Get $get = null): Round|Group => $this->destinationFor($get ? (int) $get('product_id') : 0)),
                CartItemForm::estimateHint(fn (?Get $get = null): Round|Group => $this->destinationFor($get ? (int) $get('product_id') : 0), fn (): int => $this->currentUser()->id),
                CartItemForm::preferredTierField(fn (?Get $get = null): Round|Group => $this->destinationFor($get ? (int) $get('product_id') : 0)),
                CartItemForm::notesField(),
            ])
            ->action(function (array $data): void {
                $this->putIntoCart($data);
            });
    }

    /**
     * Changes an own item — in the round while it is shopping, or waiting
     * for the next round. One that the round takes now moves there.
     */
    public function editItemAction(): Action
    {
        return Action::make('editItem')
            ->label('Ändern')
            ->icon(Heroicon::PencilSquare)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->ownItemFromArguments($arguments) !== null)
            ->modalHeading('Artikel ändern')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (array $arguments): array => ($item = $this->ownItemFromArguments($arguments)) ? CartItemForm::formData($item) : [])
            ->schema(fn (array $arguments): array => [
                Hidden::make('product_id'),
                CartItemForm::productCard(),
                ...CartItemForm::quantityFields(fn (): Round|Group => $this->destinationForItem($arguments)),
                CartItemForm::estimateHint(fn (): Round|Group => $this->destinationForItem($arguments), fn (): int => $this->currentUser()->id),
                CartItemForm::preferredTierField(fn (): Round|Group => $this->destinationForItem($arguments)),
                CartItemForm::notesField(),
            ])
            ->action(function (array $data, array $arguments): void {
                if ($editing = $this->ownItemFromArguments($arguments)) {
                    $this->putIntoCart($data, $editing);
                }
            });
    }

    public function removeItemAction(): Action
    {
        return Action::make('removeItem')
            ->label('Entfernen')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->ownItemFromArguments($arguments) !== null)
            ->requiresConfirmation()
            ->modalHeading('Artikel entfernen?')
            ->action(function (array $arguments): void {
                $item = $this->ownItemFromArguments($arguments);

                if ($item && $this->attempt(fn () => app(CartService::class)->remove($item, $this->currentUser()))) {
                    Notification::make()->title('Artikel entfernt.')->success()->send();
                }
            });
    }

    /**
     * Everything the round took over from the cart stays as it is.
     */
    public function confirmCarriedOverAction(): Action
    {
        return Action::make('confirmCarriedOver')
            ->label('Passt alles')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->size('sm')
            ->visible(fn (): bool => $this->canShop())
            ->action(function (): void {
                $round = $this->getRunningRound();

                if ($round && $this->attempt(fn () => app(CartService::class)->markReviewed($round, $this->currentUser()))) {
                    Notification::make()->title('Danke fürs Prüfen!')->success()->send();
                }
            });
    }

    public function copyPreviousOrderAction(): Action
    {
        return Action::make('copyPreviousOrder')
            ->label('Alles übernehmen')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->canShop() && $this->previousSuggestions($this->getRunningRound())->isNotEmpty())
            ->requiresConfirmation()
            ->modalHeading('Mengen aus der letzten Runde übernehmen?')
            ->modalDescription('Alle Produkte, die du letztes Mal bekommen hast und die es diesmal gibt, landen mit derselben Menge in deinem Warenkorb. Du kannst sie danach noch ändern.')
            ->action(function (): void {
                $round = $this->getRunningRound();

                if (! $round) {
                    return;
                }

                $suggestions = $this->previousSuggestions($round);

                $copied = $this->attempt(function () use ($round, $suggestions): void {
                    foreach ($suggestions as $suggestion) {
                        app(CartService::class)->save($round, $this->currentUser(), [
                            'product_id' => $suggestion['product_id'],
                            'quantity_mode' => QuantityMode::Exact->value,
                            'exact_quantity' => $suggestion['quantity'],
                        ]);
                    }
                });

                if ($copied) {
                    Notification::make()->title($suggestions->count().' Artikel übernommen.')->success()->send();
                }
            });
    }

    /**
     * One cart: the round's part while a round is running, and what waits
     * for the next round. The catalog is the round's while it is shopping
     * and you take part — otherwise the group's, for the next round.
     */
    public function getViewData(): array
    {
        $round = $this->getRunningRound();
        $group = $this->currentGroup();
        $canShop = $this->canShop();
        $participant = $round?->participantFor($this->currentUser());
        $items = $round?->cartItems()
            ->where('user_id', $this->currentUser()->id)
            ->with(['product.supplier', 'product.priceTiers', 'preferredTier'])
            ->get() ?? collect();
        $nextItems = $group->nextRoundItems()
            ->where('user_id', $this->currentUser()->id)
            ->with(['product.supplier', 'product.priceTiers', 'product.groupPriceTiers', 'preferredTier', 'returnedFrom'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $products = $canShop
            ? $this->orderableProducts($round)
            : Product::visibleTo($group)->with(['supplier', 'priceTiers'])->get();
        // Only for the round's part, which shows once you have something in it or can shop.
        $estimate = $round && ($canShop || $items->isNotEmpty()) ? app(PriceEstimator::class)->estimate($round) : null;
        $stillAvailable = Product::visibleTo($group)->whereIn('products.id', $nextItems->pluck('product_id'))->pluck('products.id');
        $suppliers = $products->pluck('supplier')->filter()->unique('id')->sortBy('name')->values();
        // With a single supplier every product would be under the same heading.
        $bySupplier = $this->bySupplier && $suppliers->count() > 1;

        return [
            'round' => $round,
            'group' => $group,
            'participant' => $participant,
            'items' => $items,
            // Both parts of the cart by supplier, like the catalog.
            'itemSections' => app(CatalogLayout::class)->itemSections($items, $this->bySupplier),
            'canShop' => $canShop,
            'isFull' => $round?->phase === RoundPhase::Shopping && $participant === null && $round->hasReachedParticipantLimit(),
            'suggestions' => $canShop ? $this->previousSuggestions($round) : collect(),
            'roundUrl' => $round ? RoundResource::getUrl('view', ['record' => $round]) : null,
            'estimate' => $estimate,
            'nextItems' => $nextItems,
            'nextItemSections' => app(CatalogLayout::class)->itemSections($nextItems, $this->bySupplier),
            // Archived since, or no longer shared with the group: only to remove.
            'unavailableIds' => $nextItems->pluck('product_id')->map(fn ($id): int => (int) $id)->diff($stillAvailable->map(fn ($id): int => (int) $id))->values()->all(),
            // Why a wish waits for the next round while the round is shopping.
            'reasons' => $canShop ? app(NextRoundItems::class)->reasonsFor($round, $this->currentUser(), $nextItems) : collect(),
            'nextRoundEstimate' => $canShop ? null : $this->nextRoundEstimate(),
            'carriedOver' => $canShop ? $items->filter(fn (CartItem $item): bool => $item->isCarriedOver())->count() : 0,
            'catalogEstimate' => $canShop ? $estimate : $this->nextRoundEstimate(),
            'catalog' => app(CatalogLayout::class)->sections($this->filterProducts($products), $bySupplier),
            'bySupplier' => $bySupplier,
            'categories' => $products->pluck('category')->filter()->unique()->sortBy(fn (ProductCategory $category): int => $category->sortOrder())->values(),
            'suppliers' => $suppliers,
            // Every product is only once in the cart — in the round until its order is chosen, or waiting.
            'myItems' => ($round?->holdsWishesOf($this->currentUser()) ? $items : collect())->concat($nextItems)->keyBy('product_id'),
            'demand' => ($canShop ? $round->activeCartItems() : $group->nextRoundItems())->get()->groupBy('product_id'),
        ];
    }

    /**
     * @return Collection<int, Product>
     */
    protected function orderableProducts(Round $round): Collection
    {
        return $round->availableProductsForCart()->with(['supplier', 'priceTiers'])->get();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    protected function filterProducts(Collection $products): Collection
    {
        $search = mb_strtolower(trim($this->search));

        return $products
            ->when($search !== '', fn (Collection $products): Collection => $products->filter(
                fn (Product $product): bool => str_contains(mb_strtolower($product->name.' '.$product->supplier?->name.' '.$product->description), $search),
            ))
            ->when($this->category !== null, fn (Collection $products): Collection => $products->filter(fn (Product $product): bool => $product->category?->value === $this->category))
            ->when($this->supplier !== null, fn (Collection $products): Collection => $products->where('supplier_id', $this->supplier))
            ->values();
    }

    /**
     * The round the group is running — the one this cart belongs to.
     */
    public function getRunningRound(): ?Round
    {
        if (! $this->hasResolvedRunningRound) {
            $group = Filament::getTenant();

            $this->runningRound = $group instanceof Group
                ? $group->runningRound()?->load(['lead', 'participants'])
                : null;
            $this->hasResolvedRunningRound = true;
        }

        return $this->runningRound;
    }

    /**
     * Products from last time that are orderable now and not yet in the
     * cart, in whole portions of today's product.
     *
     * @return Collection<int, array{product_id: int, product_name: string, quantity: float, unit: string, round_title: string}>
     */
    public function previousSuggestions(?Round $round): Collection
    {
        if ($round === null) {
            return collect();
        }

        $inCart = $this->productIdsInCart();
        $available = $round->availableProductsForCart()->pluck('products.id')->all();

        $suggestions = app(OrderHistory::class)
            ->previousQuantities($this->currentUser(), $round)
            ->filter(fn (array $suggestion): bool => in_array($suggestion['product_id'], $available, true)
                && ! in_array((int) $suggestion['product_id'], $inCart, true));
        $products = Product::query()->whereIn('id', $suggestions->pluck('product_id'))->get()->keyBy('id');

        return $suggestions
            ->map(fn (array $suggestion): array => [
                ...$suggestion,
                'quantity' => $products->get($suggestion['product_id'])?->toWholePortions($suggestion['quantity']) ?? $suggestion['quantity'],
            ])
            ->values();
    }

    protected function currentUser(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    protected function canShop(): bool
    {
        $round = $this->getRunningRound();

        return $round !== null && $this->currentUser()->can('shop', $round);
    }

    protected function currentGroup(): Group
    {
        /** @var Group $group */
        $group = Filament::getTenant();

        return $group;
    }

    /**
     * What the carts for the next round would cost with today's list
     * prices — goods only.
     */
    protected function nextRoundEstimate(): RoundEstimate
    {
        return $this->nextRoundEstimate ??= app(PriceEstimator::class)->estimateNextRound($this->currentGroup());
    }

    /**
     * Puts a wish where it belongs and says where that is.
     *
     * @param  array<string, mixed>  $data
     */
    protected function putIntoCart(array $data, ?CartItem $editing = null): void
    {
        $item = null;

        $saved = $this->attempt(function () use ($data, $editing, &$item): void {
            $item = app(CartService::class)->put($this->currentGroup(), $this->currentUser(), $data, $editing);
        });

        if ($saved && $item instanceof CartItem) {
            Notification::make()
                ->title($item->isForNextRound() ? 'Im Warenkorb für die nächste Runde.' : 'Im Warenkorb für „'.$item->round?->title.'“.')
                ->success()
                ->send();
        }
    }

    /**
     * Where a wish for the product would go.
     */
    protected function destinationFor(int $productId): Round|Group
    {
        return $this->destinations['product:'.$productId] ??= app(CartService::class)
            ->destinationFor($this->currentGroup(), $this->currentUser(), $productId);
    }

    /**
     * Where the item being changed goes when it is saved.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function destinationForItem(array $arguments): Round|Group
    {
        $key = 'item:'.(int) ($arguments['item'] ?? 0);

        if (isset($this->destinations[$key])) {
            return $this->destinations[$key];
        }

        $item = $this->ownItemFromArguments($arguments);

        return $item === null
            ? $this->currentGroup()
            : $this->destinations[$key] = app(CartService::class)
                ->destinationFor($this->currentGroup(), $this->currentUser(), (int) $item->product_id, $item);
    }

    /**
     * Below the product: where the wish goes, and what you got last time.
     */
    protected function productHint(int $productId): ?string
    {
        if ($productId <= 0) {
            return null;
        }

        $round = $this->getRunningRound();
        $destination = $this->destinationFor($productId);
        $where = match (true) {
            $destination instanceof Round => "Kommt in „{$destination->title}“.",
            $this->canShop() => "„{$round->title}“ hat das Produkt nicht — es kommt in die nächste Runde.",
            default => 'Kommt in die nächste Runde.',
        };

        return trim($where.' '.($round ? $this->previousQuantityHint($round, $productId) : ''));
    }

    /**
     * An own item that can still change: in the round while it is shopping
     * and you take part, or waiting for the next round — only of the current
     * group.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function ownItemFromArguments(array $arguments): ?CartItem
    {
        $item = CartItem::query()
            ->with('round')
            ->where('group_id', $this->currentGroup()->id)
            ->where('user_id', $this->currentUser()->id)
            ->find((int) ($arguments['item'] ?? 0));

        if ($item === null || $item->isForNextRound()) {
            return $item;
        }

        return $this->canShop() && $this->getRunningRound()->is($item->round) ? $item : null;
    }

    /**
     * The products in the own cart — each can only be added once.
     *
     * @return array<int, int>
     */
    protected function productIdsInCart(): array
    {
        return app(CartService::class)
            ->cartOf($this->currentGroup(), $this->currentUser())
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Product options grouped by category, with the supplier as suffix.
     *
     * @param  Collection<int, Product>  $products
     * @return array<string, array<int, string>>
     */
    protected function groupedProductOptions(Collection $products): array
    {
        return $products
            ->loadMissing('supplier')
            ->sortBy(fn (Product $product): string => $product->catalogSortKey())
            ->groupBy(fn (Product $product): string => $product->categoryLabel())
            ->map(fn (Collection $products): array => $products
                ->mapWithKeys(fn (Product $product): array => [
                    $product->id => $product->supplier ? $product->name.' · '.$product->supplier->name : $product->name,
                ])
                ->all())
            ->all();
    }

    protected function previousQuantityHint(Round $round, int $productId): ?string
    {
        if ($productId <= 0) {
            return null;
        }

        $previous = app(OrderHistory::class)->previousQuantities($this->currentUser(), $round)->get($productId);

        return $previous
            ? sprintf('Letztes Mal (%s) hast du %s bekommen.', $previous['round_title'], CartItem::formatAmount($previous['quantity'], $previous['unit']))
            : null;
    }

    /**
     * Runs a cart operation; a broken rule becomes a danger notification.
     */
    protected function attempt(callable $operation): bool
    {
        try {
            $operation();

            return true;
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Das hat nicht geklappt')
                ->body(collect($exception->errors())->flatten()->first())
                ->danger()
                ->send();

            return false;
        }
    }
}
