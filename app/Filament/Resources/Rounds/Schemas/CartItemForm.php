<?php

namespace App\Filament\Resources\Rounds\Schemas;

use App\Enums\QuantityMode;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Round;
use App\Services\Distribution\Demand;
use App\Services\Distribution\PackageMix;
use App\Services\Estimates\PriceEstimator;
use App\Services\Money\Money;
use App\Services\Rounds\WholePackageWish;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Form fields for a cart item, shared by "Mein Warenkorb" and the round page.
 * A wish is for a round — or, for the next one, for the group: then it is
 * priced with the group's list prices and knows no tolerance yet. The
 * closure that tells which gets the form's `Get`, so the chosen product
 * can decide.
 */
class CartItemForm
{
    /**
     * @param  Closure(Get): array<int|string, mixed>  $options  Product options, may be grouped by category.
     * @param  (Closure(Get): ?string)|null  $hint  Optional hint below the select, e.g. last time's quantity.
     * @param  (Closure(Get): Round|Group|null)|null  $roundOrGroup  Suggests whole packages for the amount of the chosen product.
     * @param  (Closure(Get): array<int, int>)|null  $taken  Products already in the cart: listed, but not to be added again — asked per option.
     */
    public static function productSelect(Closure $options, ?Closure $hint = null, ?Closure $roundOrGroup = null, ?Closure $taken = null): Select
    {
        return Select::make('product_id')
            ->label('Produkt')
            ->options(fn (Get $get): array => static::markTaken($options($get), $taken !== null ? $taken($get) : []))
            ->disableOptionWhen(fn (string $value, Get $get): bool => $taken !== null && in_array((int) $value, $taken($get), true))
            ->searchable()
            ->preload()
            ->required()
            ->live()
            ->afterStateUpdated(static::afterAmountChanged($roundOrGroup))
            ->helperText($hint)
            ->columnSpanFull();
    }

    /**
     * A cart item as these fields show it.
     *
     * @return array<string, mixed>
     */
    public static function formData(CartItem $item): array
    {
        return [
            ...$item->only(['product_id', 'exact_quantity', 'min_quantity', 'max_quantity', 'preferred_price_tier_id', 'exact_only', 'notes']),
            'quantity_mode' => $item->quantity_mode->value,
            'whole_packages' => $item->wantsWholePackages(),
        ];
    }

    public static function productCard(): Placeholder
    {
        return Placeholder::make('product_card')
            ->hiddenLabel()
            ->visible(fn (Get $get): bool => (int) $get('product_id') > 0)
            ->content(fn (Get $get): Htmlable => static::renderProductCard((int) $get('product_id')))
            ->columnSpanFull();
    }

    /**
     * The kind of quantity and its inputs side by side in one row — with
     * the round (or the group) also whether an exact amount comes in whole
     * packages or stays exactly as it is.
     *
     * @param  (Closure(Get): Round|Group|null)|null  $roundOrGroup
     * @return array<int, mixed>
     */
    public static function quantityFields(?Closure $roundOrGroup = null): array
    {
        return [
            Flex::make([
                ToggleButtons::make('quantity_mode')
                    ->label('Mengenangabe')
                    ->options(QuantityMode::class)
                    ->default(QuantityMode::Exact->value)
                    ->required()
                    ->inline()
                    ->live()
                    ->afterStateUpdated(static::afterAmountChanged($roundOrGroup))
                    ->grow(false),
                ...static::quantityInputs($roundOrGroup),
            ])
                ->from('sm')
                ->columnSpanFull(),
            ...($roundOrGroup !== null ? static::exactnessFields($roundOrGroup) : []),
        ];
    }

    /**
     * Whole, unopened packages for an amount that fills them exactly — by
     * default when that size is the cheapest per unit anyway — and, in a
     * round with a tolerance, an exact amount that stays as it is.
     *
     * @param  Closure(Get): Round|Group|null  $roundOrGroup
     * @return array<int, Toggle>
     */
    private static function exactnessFields(Closure $roundOrGroup): array
    {
        return [
            Toggle::make('whole_packages')
                ->label(fn (Get $get): string => 'Ganz und ungeöffnet: '.static::describeWholePackages($get, $roundOrGroup($get)))
                ->helperText(fn (Get $get): string => static::wholePackagesHelp($get, $roundOrGroup($get)))
                ->visible(fn (Get $get): bool => static::wholePackageMix($get, $roundOrGroup($get)) !== null)
                // Left out when the form was filled: the default for the amount.
                ->afterStateHydrated(fn (Toggle $component, Get $get, mixed $state) => $component->state(
                    $state === null ? static::suggestsWholePackages($get, $roundOrGroup($get)) : (bool) $state,
                ))
                ->live()
                ->columnSpanFull(),
            Toggle::make('exact_only')
                ->label('Genau diese Menge')
                ->helperText(fn (Get $get): string => 'Geht ein Gebinde nicht auf, passt die Runde exakte Mengen um bis zu ±'.static::tolerancePercent($roundOrGroup($get)).' % an — deine bleibt dann, wie sie ist.')
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact
                    && static::tolerancePercent($roundOrGroup($get)) > 0
                    && ! static::takesWholePackages($get, $roundOrGroup($get)))
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => static::dropUnfittingPackSize($get, $set, $roundOrGroup($get)))
                ->columnSpanFull(),
        ];
    }

    /**
     * After the amount changed: whole packages as by default, and a chosen
     * pack size only as long as it still meets the wish.
     *
     * @param  (Closure(Get): Round|Group|null)|null  $roundOrGroup
     */
    private static function afterAmountChanged(?Closure $roundOrGroup): Closure
    {
        return function (Get $get, Set $set) use ($roundOrGroup): void {
            $context = $roundOrGroup !== null ? $roundOrGroup($get) : null;

            if ($context !== null) {
                $set('whole_packages', static::suggestsWholePackages($get, $context));
            }

            static::dropUnfittingPackSize($get, $set, $context);
        };
    }

    private static function dropUnfittingPackSize(Get $get, Set $set, Round|Group|null $roundOrGroup): void
    {
        $tierId = (int) $get('preferred_price_tier_id');

        if ($tierId > 0 && ! static::fittingPackSizes($get, $roundOrGroup)->contains('id', $tierId)) {
            $set('preferred_price_tier_id', null);
        }
    }

    /**
     * Amounts come in whole portions of the product — whole jars, whole
     * 350 g packs, half kilograms from the sack — or in hundredths for
     * products that go out in whole packages. The browser counts the step
     * from the min value, so both stay on that grid: a min of 0.001 would
     * reject 0.1 or 5 and only accept 0.101 or 5.001.
     *
     * @return array<int, TextInput>
     */
    private static function quantityInputs(?Closure $roundOrGroup): array
    {
        return [
            TextInput::make('exact_quantity')
                ->label('Exakte Menge')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($roundOrGroup))
                ->numeric()
                ->minValue(fn (Get $get): float => static::stepFor($get))
                ->step(fn (Get $get): float => static::stepFor($get))
                ->suffix(fn (Get $get): ?string => static::unitFor($get))
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact)
                ->required(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact),
            TextInput::make('min_quantity')
                ->label('Mindestens')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($roundOrGroup))
                ->numeric()
                ->minValue(0)
                ->step(fn (Get $get): float => static::stepFor($get))
                ->suffix(fn (Get $get): ?string => static::unitFor($get))
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible)
                ->required(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible),
            TextInput::make('max_quantity')
                ->label('Höchstens')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($roundOrGroup))
                ->numeric()
                ->minValue(fn (Get $get): float => static::stepFor($get))
                ->gte('min_quantity')
                ->step(fn (Get $get): float => static::stepFor($get))
                ->suffix(fn (Get $get): ?string => static::unitFor($get))
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible)
                ->required(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible),
        ];
    }

    /**
     * Only asked for products with pack sizes that can't be split, e.g.
     * spaghetti in 250 g packs or 2 kg bags — and only when more than one of
     * them meets the wish: nobody wanting 0,25 to 0,5 kg picks a 2 kg bag.
     *
     * @param  (Closure(Get): Round|Group|null)|null  $roundOrGroup  A round's tolerance widens exact wishes.
     */
    public static function preferredTierField(?Closure $roundOrGroup = null): Select
    {
        return Select::make('preferred_price_tier_id')
            ->label('Packungsgröße')
            ->placeholder('Automatisch passend zur Menge')
            ->options(fn (Get $get): array => static::fittingPackSizes($get, $roundOrGroup ? $roundOrGroup($get) : null)
                ->mapWithKeys(fn (PriceTier $tier): array => [$tier->id => $tier->label.' · '.$tier->formattedPrice()])
                ->all())
            ->visible(fn (Get $get): bool => static::fittingPackSizes($get, $roundOrGroup ? $roundOrGroup($get) : null)->count() > 1)
            ->live()
            ->helperText('Jede Packung geht ganz an eine Person — welche Größe hättest du gern? Zur Wahl stehen die, die zu deiner Menge passen.')
            ->columnSpanFull();
    }

    /**
     * What the wish would probably cost — with the wishes of everybody else
     * in the round (or of the others' carts for the next round), updated
     * while typing.
     *
     * @param  Closure(Get): Round|Group|null  $roundOrGroup
     * @param  Closure(Get): ?int  $userId  Whose wish it is.
     */
    public static function estimateHint(Closure $roundOrGroup, Closure $userId): Text
    {
        return Text::make(function (Get $get) use ($roundOrGroup, $userId): string {
            $product = static::visibleProduct($get);
            [$min, $max] = static::wishedRange($get);
            $context = $roundOrGroup($get);
            $owner = $userId($get);
            $whole = static::takesWholePackages($get, $context);

            $tierId = $product?->isPortioned() ? null : (((int) $get('preferred_price_tier_id')) ?: null);

            $estimate = $product && $context && $owner && $max > 0
                ? app(PriceEstimator::class)->estimateWish($context, $product, $owner, $min, $max, $tierId, $whole)
                : null;

            if ($estimate === null) {
                return '';
            }

            $price = $estimate['from'] === $estimate['to']
                ? Money::format($estimate['to'])
                : Money::format($estimate['from']).' – '.Money::format($estimate['to']);
            $perUnit = $estimate['perUnit'] !== null
                ? ' ('.number_format($estimate['perUnit'] / 100, 2, ',', '.').' € / '.$product->unitLabel().($whole ? ' für deine ganzen Gebinde)' : ' bei der aktuellen Gesamtmenge der Gruppe)')
                : '';

            if ($context instanceof Group) {
                return 'Voraussichtlich '.$price.' Warenwert'.$perUnit.' mit den Listenpreisen — Beiträge und Versand kommen mit der Runde dazu.';
            }

            $tolerance = static::tolerancePercent($context) > 0 && static::mode($get) === QuantityMode::Exact && ! $whole && ! $get('exact_only')
                ? ' Geht ein Gebinde nicht auf, kann sich eine exakte Menge um bis zu ±'.static::tolerancePercent($context).' % ändern.'
                : '';

            return 'Voraussichtlich '.$price.' inkl. Beiträge'.$perUnit.' — Versand kommt nach den Rückmeldungen der Lieferanten dazu.'.$tolerance;
        })
            ->visible(fn (Get $get): bool => (int) $get('product_id') > 0 && static::wishedRange($get)[1] > 0)
            ->columnSpanFull();
    }

    public static function notesField(): Textarea
    {
        return Textarea::make('notes')
            ->label('Notiz (optional)')
            ->rows(2)
            ->maxLength(1000)
            ->columnSpanFull();
    }

    /**
     * Only products the current group may see are rendered — the id comes
     * from form state and could be tampered with.
     */
    public static function renderProductCard(int $productId): Htmlable
    {
        $tenant = Filament::getTenant();

        $product = $productId > 0
            ? Product::withTrashed()
                ->visibleTo($tenant instanceof Group ? $tenant : null)
                ->with(['supplier', 'priceTiers', 'groupPriceTiers'])
                ->find($productId)
            : null;

        return new HtmlString(
            view('components.foodpecker.product-card', [
                'product' => $product,
                'compact' => false,
                'showDescription' => true,
                'showPricing' => true,
            ])->render()
        );
    }

    /**
     * The whole packages an exact amount comes in — for products that are
     * weighed out.
     */
    private static function wholePackageMix(Get $get, Round|Group|null $roundOrGroup): ?PackageMix
    {
        $product = static::visibleProduct($get);

        return $roundOrGroup !== null && $product !== null && static::mode($get) === QuantityMode::Exact
            ? app(WholePackageWish::class)->mixFor($roundOrGroup, $product, (float) $get('exact_quantity'))
            : null;
    }

    private static function suggestsWholePackages(Get $get, Round|Group|null $roundOrGroup): bool
    {
        $product = static::visibleProduct($get);

        return $roundOrGroup !== null && $product !== null && static::mode($get) === QuantityMode::Exact
            && app(WholePackageWish::class)->isSuggested($roundOrGroup, $product, (float) $get('exact_quantity'));
    }

    private static function takesWholePackages(Get $get, Round|Group|null $roundOrGroup): bool
    {
        return (bool) $get('whole_packages') && static::wholePackageMix($get, $roundOrGroup) !== null;
    }

    /**
     * E.g. "1 × 25 kg Sack, 1 × 5 kg abgepackt".
     */
    private static function describeWholePackages(Get $get, Round|Group|null $roundOrGroup): string
    {
        return static::wholePackageMix($get, $roundOrGroup)?->describe() ?? '';
    }

    private static function wholePackagesHelp(Get $get, Round|Group|null $roundOrGroup): string
    {
        $help = 'Du bekommst die Gebinde verschlossen, wie sie vom Lieferanten kommen, und zahlst genau ihren Preis — am Rest geöffneter Gebinde zahlst du nichts mit. Sonst wird deine Menge aus den Gebinden der Gruppe abgewogen.';
        $mix = static::wholePackageMix($get, $roundOrGroup);
        $product = static::visibleProduct($get);
        $wholePackages = app(WholePackageWish::class);
        $cheapest = $roundOrGroup !== null && $product !== null ? $wholePackages->cheapestOption($roundOrGroup, $product) : null;

        if ($mix === null || $cheapest === null || $wholePackages->perUnit($mix) <= $wholePackages->perUnit($cheapest)) {
            return $help;
        }

        return $help.' Das kostet mehr: '.$wholePackages->formatPerUnit($mix, $product).' statt '.$wholePackages->formatPerUnit($cheapest, $product).' ('.$cheapest->label.').';
    }

    /**
     * Only products the current group may see — the id comes from form
     * state and could be tampered with.
     */
    private static function visibleProduct(Get $get): ?Product
    {
        $productId = (int) $get('product_id');
        $tenant = Filament::getTenant();

        return $productId > 0
            ? Product::withTrashed()->visibleTo($tenant instanceof Group ? $tenant : null)->with(['priceTiers', 'groupPriceTiers'])->find($productId)
            : null;
    }

    /**
     * @return array{0: float, 1: float}
     */
    private static function wishedRange(Get $get): array
    {
        return static::mode($get) === QuantityMode::Flexible
            ? [(float) $get('min_quantity'), (float) $get('max_quantity')]
            : [(float) $get('exact_quantity'), (float) $get('exact_quantity')];
    }

    /**
     * How far a round moves exact wishes, in percent — wishes for the next
     * round know no tolerance yet.
     */
    private static function tolerancePercent(Round|Group|null $roundOrGroup): int
    {
        return (int) round(($roundOrGroup?->quantityTolerance() ?? 0.0) * 100);
    }

    /**
     * @param  array<int|string, mixed>  $options  May be grouped by category.
     * @param  array<int, int>  $taken
     * @return array<int|string, mixed>
     */
    private static function markTaken(array $options, array $taken): array
    {
        return collect($options)
            ->map(fn (mixed $label, int|string $value): mixed => match (true) {
                is_array($label) => static::markTaken($label, $taken),
                in_array((int) $value, $taken, true) => $label.' · schon im Warenkorb',
                default => $label,
            })
            ->all();
    }

    private static function mode(Get $get): ?QuantityMode
    {
        $mode = $get('quantity_mode');

        return $mode instanceof QuantityMode ? $mode : QuantityMode::tryFrom((string) $mode);
    }

    private static function unitFor(Get $get): ?string
    {
        $productId = (int) $get('product_id');

        return $productId > 0 ? Product::withTrashed()->find($productId)?->unitLabel() : null;
    }

    /**
     * One portion of the chosen product, or a hundredth when it goes out in
     * whole packages.
     */
    private static function stepFor(Get $get): float
    {
        $productId = (int) $get('product_id');

        return ($productId > 0 ? Product::withTrashed()->find($productId)?->portionSize() : null) ?? 0.01;
    }

    /**
     * The pack sizes of a product that goes out in whole packages, whole
     * packages of which can meet the wish — all of them until an amount is
     * typed in.
     *
     * @return Collection<int, PriceTier>
     */
    private static function fittingPackSizes(Get $get, Round|Group|null $roundOrGroup): Collection
    {
        $product = static::visibleProduct($get);

        if ($product === null || $product->isPortioned()) {
            return collect();
        }

        [$min, $max] = static::wishedRange($get);
        $tenant = Filament::getTenant();
        $tiers = $product->tiersFor($tenant instanceof Group ? $tenant : null);

        if ($max <= 0) {
            return $tiers;
        }

        $wish = new Demand(0, $min, $max, adjustable: ! $get('exact_only'));

        return $tiers
            ->filter(fn (PriceTier $tier): bool => $wish->isMetBy((float) $tier->package_amount, $roundOrGroup?->quantityTolerance() ?? 0.0))
            ->values();
    }
}
