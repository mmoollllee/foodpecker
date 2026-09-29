<?php

namespace App\Services\Rounds;

use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Round;
use App\Models\RoundParticipant;
use App\Models\User;
use App\Services\Distribution\Demand;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and removes cart items — the rules are the same no matter
 * whether somebody uses "Mein Warenkorb" or the round page.
 */
class CartService
{
    public function __construct(private WholePackageWish $wholePackages) {}

    /**
     * For products that are weighed out, "whole_packages" asks for the amount
     * in unopened packages; left out, it is the default for the amount.
     * "exact_only" keeps an exact amount from the round's tolerance; left
     * out, it stays as it was.
     *
     * @param  array{product_id: int|string, quantity_mode: string|QuantityMode, exact_quantity?: mixed, min_quantity?: mixed, max_quantity?: mixed, preferred_price_tier_id?: int|string|null, whole_packages?: bool|string|null, exact_only?: bool|string|null, notes?: string|null}  $data
     */
    public function save(Round $round, User $user, array $data): CartItem
    {
        $this->ensure($round->phase === RoundPhase::Shopping, 'Warenkörbe können nur in der Einkaufsphase geändert werden.');
        $this->ensure($round->group->hasMember($user), 'Nur Mitglieder der Gruppe können mitbestellen.');

        $participant = $round->participantFor($user);

        $this->ensure(! $participant?->removed, 'Diese Person wurde aus der Runde ausgeschlossen.');
        $this->ensure(
            $participant !== null || ! $round->hasReachedParticipantLimit(),
            sprintf('Die Runde ist voll (maximal %d Teilnehmer).', $round->max_participants),
        );

        $productId = (int) $data['product_id'];
        $product = $round->availableProductsForCart()->whereKey($productId)->first();
        $this->ensure($product !== null, 'Dieses Produkt ist in dieser Runde nicht bestellbar.');

        $mode = $data['quantity_mode'] instanceof QuantityMode
            ? $data['quantity_mode']
            : QuantityMode::from($data['quantity_mode']);

        $quantities = $this->quantities($product, $mode, $data);
        $key = ['round_id' => $round->id, 'user_id' => $user->id, 'product_id' => $productId];
        $exactOnly = $mode === QuantityMode::Exact && (array_key_exists('exact_only', $data) && $data['exact_only'] !== null
            ? filter_var($data['exact_only'], FILTER_VALIDATE_BOOL)
            : (bool) CartItem::query()->where($key)->value('exact_only'));

        $wholePackages = $product->isPortioned() && $this->wantsWholePackages($round, $product, $quantities['exact_quantity'], $data);
        // A pack size to choose only exists for products that go out in whole packages anyway.
        $preferredTierId = $product->isPortioned() ? null : $this->preferredTierId($round, $product, $quantities, $exactOnly, $data['preferred_price_tier_id'] ?? null);

        return DB::transaction(function () use ($round, $user, $key, $mode, $quantities, $preferredTierId, $wholePackages, $exactOnly, $data): CartItem {
            RoundParticipant::firstOrCreate(['round_id' => $round->id, 'user_id' => $user->id]);

            return CartItem::updateOrCreate($key, [
                'quantity_mode' => $mode,
                ...$quantities,
                'preferred_price_tier_id' => $preferredTierId,
                'exact_only' => $exactOnly,
                'whole_packages' => $wholePackages,
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }

    /**
     * People remove their own items; the lead may remove anybody's.
     */
    public function remove(CartItem $item, User $by): void
    {
        $round = $item->round;

        $this->ensure($round->phase === RoundPhase::Shopping, 'Warenkörbe können nur in der Einkaufsphase geändert werden.');
        $this->ensure(
            $item->user_id === $by->id || $round->isManagedBy($by),
            'Du kannst nur deine eigenen Artikel entfernen.',
        );

        $item->delete();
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
    private function wantsWholePackages(Round $round, Product $product, ?float $exact, array $data): bool
    {
        if ($exact === null) {
            return false;
        }

        if (! array_key_exists('whole_packages', $data) || $data['whole_packages'] === null) {
            return $this->wholePackages->isSuggested($round, $product, $exact);
        }

        if (! filter_var($data['whole_packages'], FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $this->ensure($this->wholePackages->mixFor($round, $product, $exact) !== null, sprintf(
            '%s passt nicht in ganze Gebinde — bitte eine Menge wählen, die sich genau aus Gebinden zusammensetzen lässt.',
            CartItem::formatAmount($exact, $product->unitLabel()),
        ));

        return true;
    }

    /**
     * The pack size for a product that goes out in whole packages — only one
     * whole packages of which can meet the wish, the round's tolerance
     * included.
     *
     * @param  array{exact_quantity: float|null, min_quantity: float|null, max_quantity: float|null}  $quantities
     */
    private function preferredTierId(Round $round, Product $product, array $quantities, bool $exactOnly, mixed $tierId): ?int
    {
        $tier = blank($tierId) ? null : PriceTier::query()->where('product_id', $product->id)->visibleTo($round->group_id)->whereKey((int) $tierId)->first();

        if ($tier === null) {
            return null;
        }

        $wish = new Demand(
            userId: 0,
            min: (float) ($quantities['exact_quantity'] ?? $quantities['min_quantity']),
            max: (float) ($quantities['exact_quantity'] ?? $quantities['max_quantity']),
            adjustable: ! $exactOnly,
        );

        $this->ensure($wish->isMetBy((float) $tier->package_amount, $round->quantityTolerance()), sprintf(
            '%s passt nicht zu %s — bitte eine passende Packungsgröße wählen.',
            $tier->label,
            CartItem::formatRange($wish->min, $wish->max, $product->unitLabel()),
        ));

        return $tier->id;
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['cart' => $message]);
        }
    }
}
