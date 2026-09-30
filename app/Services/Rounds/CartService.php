<?php

namespace App\Services\Rounds;

use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Round;
use App\Models\RoundParticipant;
use App\Models\User;
use App\Services\Distribution\Demand;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and removes cart items — the rules are the same no matter
 * whether somebody uses "Mein Warenkorb" or the round page. A wish goes into
 * the round that is shopping, or, when that round can't take it, waits in
 * the cart for the next round — with the same rules for amounts, whole
 * packages and pack sizes.
 */
class CartService
{
    public function __construct(private WholePackageWish $wholePackages) {}

    /**
     * "In den Warenkorb": the wish goes where it belongs
     * (`destinationFor()`). Every product is only once in the cart — a new
     * wish for one that is there already is refused, it gets changed there.
     * A wish for the next round that the round takes now moves there.
     *
     * @param  array<string, mixed>  $data  As for `save()`; the product of an edited item stays.
     */
    public function put(Group $group, User $user, array $data, ?CartItem $editing = null): CartItem
    {
        $this->ensure(
            $editing === null || ((int) $editing->user_id === (int) $user->id && (int) $editing->group_id === (int) $group->id),
            'Du kannst nur deine eigenen Artikel ändern.',
        );

        $data = [...$data, 'product_id' => (int) ($editing?->product_id ?? $data['product_id'])];

        if ($editing === null) {
            $this->ensureNotInCart($this->wishInCart($group, $user, $data['product_id']));
        }

        $destination = $this->destinationFor($group, $user, $data['product_id'], $editing);

        return $destination instanceof Group
            ? $this->saveForNextRound($group, $user, $data)
            : $this->save($destination, $user, $data);
    }

    /**
     * Where a wish goes: into the round that is shopping when it sells the
     * product and the person may shop there — otherwise it waits for the
     * next round. An item of a round stays in it.
     */
    public function destinationFor(Group $group, User $user, int $productId, ?CartItem $editing = null): Round|Group
    {
        if ($editing !== null && ! $editing->isForNextRound()) {
            return $editing->round;
        }

        $round = $group->runningRound();

        $roundTakesIt = $round !== null
            && $round->phase === RoundPhase::Shopping
            && $user->can('shop', $round)
            && $round->availableProductsForCart()->whereKey($productId)->exists();

        return $roundTakesIt ? $round : $group;
    }

    /**
     * What is in the person's cart, every product at most once: the wishes
     * for the next round, and those in the running round until its order is
     * chosen — it can go back to shopping until then.
     *
     * @return Builder<CartItem>
     */
    public function cartOf(Group $group, User $user): Builder
    {
        $round = $group->runningRound();

        return CartItem::query()
            ->where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('round_id')
                ->when($round?->holdsWishesOf($user), fn (Builder $query): Builder => $query->orWhere('round_id', $round->id)));
    }

    /**
     * For products that are weighed out, "whole_packages" asks for the amount
     * in unopened packages; left out, it is the default for the amount.
     * "exact_only" keeps an exact amount from the round's tolerance; left
     * out, it stays as it was. A wish its owner changed counts as looked at:
     * it is no longer flagged as carried over — one somebody else changed
     * (the lead on the round page) still is, and so is one of the owner's
     * wishes for the next round that somebody else moves into the round.
     *
     * @param  array{product_id: int|string, quantity_mode: string|QuantityMode, exact_quantity?: mixed, min_quantity?: mixed, max_quantity?: mixed, preferred_price_tier_id?: int|string|null, whole_packages?: bool|string|null, exact_only?: bool|string|null, notes?: string|null}  $data
     * @param  User|null  $by  Who changes the wish, if not its owner.
     */
    public function save(Round $round, User $user, array $data, ?User $by = null): CartItem
    {
        [$product, $wish] = $this->validateForRound($round, $user, $data);
        $byOwner = $by === null || $by->is($user);

        return DB::transaction(function () use ($round, $user, $product, $wish, $byOwner): CartItem {
            RoundParticipant::firstOrCreate(['round_id' => $round->id, 'user_id' => $user->id]);

            // Every product only once in the cart: a wish for the next round moves into the round.
            $moved = CartItem::query()->forNextRound()
                ->where(['group_id' => $round->group_id, 'user_id' => $user->id, 'product_id' => $product->id])
                ->delete() > 0;

            return CartItem::updateOrCreate(
                ['round_id' => $round->id, 'user_id' => $user->id, 'product_id' => $product->id],
                [...$wish, 'group_id' => $round->group_id, ...match (true) {
                    $byOwner => ['carried_over_at' => null],
                    $moved => ['carried_over_at' => now()],
                    default => [],
                }],
            );
        });
    }

    /**
     * What keeps a wish out of the round's cart — nothing is saved. Null
     * when it fits as it is.
     *
     * @param  array<string, mixed>  $data  As for `save()`.
     */
    public function problemWith(Round $round, User $user, array $data): ?string
    {
        try {
            $this->validateForRound($round, $user, $data);
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }

        return null;
    }

    /**
     * Puts a wish into the cart for the group's next round, which takes it
     * over when it starts — not while the running round still holds a wish
     * of the person for the product.
     *
     * @param  array<string, mixed>  $data  As for `save()`.
     */
    public function saveForNextRound(Group $group, User $user, array $data): CartItem
    {
        $this->ensure($group->hasMember($user), 'Nur Mitglieder der Gruppe können etwas in den Warenkorb legen.');

        $product = Product::visibleTo($group)->whereKey((int) $data['product_id'])->first();
        $this->ensure($product !== null, 'Dieses Produkt gibt es in der Gruppe nicht.');

        // The own wish for the next round is changed here; one in the round stays there.
        $wish = $this->wishInCart($group, $user, $product->id);
        $this->ensureNotInCart($wish?->isForNextRound() ? null : $wish);

        return DB::transaction(function () use ($group, $user, $product, $data): CartItem {
            $item = $group->nextRoundItems()
                ->where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first()
                ?? new CartItem(['group_id' => $group->id, 'user_id' => $user->id, 'product_id' => $product->id]);

            $item->fill($this->wish($group, $product, $data, (bool) $item->exact_only))->save();

            return $item;
        });
    }

    /**
     * People remove their own items; the lead may remove anybody's in the
     * round. Items for the next round only their owner.
     */
    public function remove(CartItem $item, User $by): void
    {
        if ($item->isForNextRound()) {
            $this->ensure((int) $item->user_id === (int) $by->id, 'Du kannst nur deine eigenen Artikel entfernen.');

            $item->delete();

            return;
        }

        $round = $item->round;

        $this->ensure($round->phase === RoundPhase::Shopping, 'Warenkörbe können nur in der Einkaufsphase geändert werden.');
        $this->ensure(
            $item->user_id === $by->id || $round->isManagedBy($by),
            'Du kannst nur deine eigenen Artikel entfernen.',
        );

        $item->delete();
    }

    /**
     * Everything the round took over from the own cart has been looked at
     * and stays as it is.
     */
    public function markReviewed(Round $round, User $user): int
    {
        return $round->cartItems()
            ->where('user_id', $user->id)
            ->whereNotNull('carried_over_at')
            ->update(['carried_over_at' => null]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Product, 1: array<string, mixed>}
     */
    private function validateForRound(Round $round, User $user, array $data): array
    {
        $this->ensure($round->phase === RoundPhase::Shopping, 'Warenkörbe können nur in der Einkaufsphase geändert werden.');
        $this->ensure($round->group->hasMember($user), 'Nur Mitglieder der Gruppe können mitbestellen.');

        $participant = $round->participantFor($user);

        $this->ensure(! $participant?->removed, 'Diese Person wurde aus der Runde ausgeschlossen.');
        $this->ensure(
            $participant !== null || ! $round->hasReachedParticipantLimit(),
            sprintf('Die Runde ist voll (maximal %d Teilnehmer).', $round->max_participants),
        );

        $product = $round->availableProductsForCart()->whereKey((int) $data['product_id'])->first();
        $this->ensure($product !== null, 'Dieses Produkt ist in dieser Runde nicht bestellbar.');

        $exactOnlyBefore = (bool) CartItem::query()
            ->where(['round_id' => $round->id, 'user_id' => $user->id, 'product_id' => $product->id])
            ->value('exact_only');

        return [$product, $this->wish($round, $product, $data, $exactOnlyBefore)];
    }

    /**
     * The wish in whole portions — with whole packages and a pack size only
     * where they fit, priced in the round or with the group's list prices.
     *
     * @param  array<string, mixed>  $data
     * @return array{quantity_mode: QuantityMode, exact_quantity: float|null, min_quantity: float|null, max_quantity: float|null, preferred_price_tier_id: int|null, exact_only: bool, whole_packages: bool, notes: string|null}
     */
    private function wish(Round|Group $roundOrGroup, Product $product, array $data, bool $exactOnlyBefore): array
    {
        $mode = $data['quantity_mode'] instanceof QuantityMode
            ? $data['quantity_mode']
            : QuantityMode::from($data['quantity_mode']);

        $quantities = $this->quantities($product, $mode, $data);
        $exactOnly = $mode === QuantityMode::Exact && (array_key_exists('exact_only', $data) && $data['exact_only'] !== null
            ? filter_var($data['exact_only'], FILTER_VALIDATE_BOOL)
            : $exactOnlyBefore);

        $wholePackages = $product->isPortioned() && $this->wantsWholePackages($roundOrGroup, $product, $quantities['exact_quantity'], $data);

        return [
            'quantity_mode' => $mode,
            ...$quantities,
            // A pack size to choose only exists for products that go out in whole packages anyway.
            'preferred_price_tier_id' => $product->isPortioned() ? null : $this->preferredTierId($roundOrGroup, $product, $quantities, $exactOnly, $data['preferred_price_tier_id'] ?? null),
            'exact_only' => $exactOnly,
            'whole_packages' => $wholePackages,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{exact_quantity: float|null, min_quantity: float|null, max_quantity: float|null}
     */
    private function quantities(Product $product, QuantityMode $mode, array $data): array
    {
        if ($mode === QuantityMode::Exact) {
            $exact = (float) ($data['exact_quantity'] ?? 0);
            $this->ensure($exact > 0, 'Die Menge muss größer als 0 sein.');
            $this->ensureWholePortions($product, $exact);

            return ['exact_quantity' => $exact, 'min_quantity' => null, 'max_quantity' => null];
        }

        $min = (float) ($data['min_quantity'] ?? 0);
        $max = (float) ($data['max_quantity'] ?? 0);

        $this->ensure($min >= 0 && $max > 0, 'Bitte eine Mindest- und eine Maximalmenge angeben.');
        $this->ensure($min <= $max, 'Die Mindestmenge darf nicht größer als die Maximalmenge sein.');
        $this->ensureWholePortions($product, $min, $max);

        return ['exact_quantity' => null, 'min_quantity' => $min, 'max_quantity' => $max];
    }

    private function ensureWholePortions(Product $product, float ...$quantities): void
    {
        foreach ($quantities as $quantity) {
            $this->ensure($product->isWholePortions($quantity), sprintf(
                '%s wird in Portionen zu %s verteilt — bitte ein Vielfaches davon angeben.',
                $product->name,
                CartItem::formatAmount((float) $product->portionSize(), $product->unitLabel()),
            ));
        }
    }

    /**
     * Whether an exact amount of a product that is weighed out comes in
     * unopened packages — as asked for, or the default for the amount.
     * Ranges are always weighed out.
     *
     * @param  array<string, mixed>  $data
     */
    private function wantsWholePackages(Round|Group $roundOrGroup, Product $product, ?float $exact, array $data): bool
    {
        if ($exact === null) {
            return false;
        }

        if (! array_key_exists('whole_packages', $data) || $data['whole_packages'] === null) {
            return $this->wholePackages->isSuggested($roundOrGroup, $product, $exact);
        }

        if (! filter_var($data['whole_packages'], FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $this->ensure($this->wholePackages->mixFor($roundOrGroup, $product, $exact) !== null, sprintf(
            '%s passt nicht in ganze Gebinde — bitte eine Menge wählen, die sich genau aus Gebinden zusammensetzen lässt.',
            CartItem::formatAmount($exact, $product->unitLabel()),
        ));

        return true;
    }

    /**
     * The pack size for a product that goes out in whole packages — only one
     * whole packages of which can meet the wish, the round's tolerance
     * included. Wishes for the next round know no tolerance yet.
     *
     * @param  array{exact_quantity: float|null, min_quantity: float|null, max_quantity: float|null}  $quantities
     */
    private function preferredTierId(Round|Group $roundOrGroup, Product $product, array $quantities, bool $exactOnly, mixed $tierId): ?int
    {
        $groupId = $roundOrGroup instanceof Round ? $roundOrGroup->group_id : $roundOrGroup->id;
        $tier = blank($tierId) ? null : PriceTier::query()->where('product_id', $product->id)->visibleTo($groupId)->whereKey((int) $tierId)->first();

        if ($tier === null) {
            return null;
        }

        $wish = new Demand(
            userId: 0,
            min: (float) ($quantities['exact_quantity'] ?? $quantities['min_quantity']),
            max: (float) ($quantities['exact_quantity'] ?? $quantities['max_quantity']),
            adjustable: ! $exactOnly,
        );

        $this->ensure($wish->isMetBy((float) $tier->package_amount, $roundOrGroup->quantityTolerance()), sprintf(
            '%s passt nicht zu %s — bitte eine passende Packungsgröße wählen.',
            $tier->label,
            CartItem::formatRange($wish->min, $wish->max, $product->unitLabel()),
        ));

        return $tier->id;
    }

    /**
     * The person's wish for the product in their cart, if there is one.
     */
    private function wishInCart(Group $group, User $user, int $productId): ?CartItem
    {
        return $this->cartOf($group, $user)->where('product_id', $productId)->with(['product', 'round'])->first();
    }

    /**
     * Every product only once in the cart.
     */
    private function ensureNotInCart(?CartItem $wish): void
    {
        if ($wish === null) {
            return;
        }

        $this->ensure(false, $wish->isForNextRound() || $wish->round?->phase === RoundPhase::Shopping
            ? sprintf('„%s“ ist schon in deinem Warenkorb — ändere es dort.', $wish->product?->name)
            : sprintf('„%s“ liegt schon in deinem Warenkorb für „%s“. Für die nächste Runde kannst du es hineinlegen, sobald die Bestellung steht.', $wish->product?->name, $wish->round?->title));
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['cart' => $message]);
        }
    }
}
