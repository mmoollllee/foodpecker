<?php

namespace App\Filament\Resources\Rounds\Schemas;

use App\Enums\QuantityMode;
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
 */
class CartItemForm
{
    /**
     * @param  Closure(Get): array<int|string, mixed>  $options  Product options, may be grouped by category.
     * @param  (Closure(Get): ?string)|null  $hint  Optional hint below the select, e.g. last time's quantity.
     * @param  (Closure(): ?Round)|null  $round  Suggests whole packages for the amount of the chosen product.
     */
    public static function productSelect(Closure $options, ?Closure $hint = null, ?Closure $round = null): Select
    {
        return Select::make('product_id')
            ->label('Produkt')
            ->options($options)
            ->searchable()
            ->preload()
            ->required()
            ->live()
            ->afterStateUpdated(static::afterAmountChanged($round))
            ->helperText($hint)
            ->columnSpanFull();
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
     * the round also whether an exact amount comes in whole packages or
     * stays exactly as it is.
     *
     * @param  (Closure(): ?Round)|null  $round
     * @return array<int, mixed>
     */
    public static function quantityFields(?Closure $round = null): array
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
                    ->afterStateUpdated(static::afterAmountChanged($round))
                    ->grow(false),
                ...static::quantityInputs($round),
            ])
                ->from('sm')
                ->columnSpanFull(),
            ...($round !== null ? static::exactnessFields($round) : []),
        ];
    }

    /**
     * Whole, unopened packages for an amount that fills them exactly — by
     * default when that size is the cheapest per unit anyway — and, in a
     * round with a tolerance, an exact amount that stays as it is.
     *
     * @param  Closure(): ?Round  $round
     * @return array<int, Toggle>
     */
    private static function exactnessFields(Closure $round): array
    {
        return [
            Toggle::make('whole_packages')
                ->label(fn (Get $get): string => 'Ganz und ungeöffnet: '.static::describeWholePackages($get, $round()))
                ->helperText(fn (Get $get): string => static::wholePackagesHelp($get, $round()))
                ->visible(fn (Get $get): bool => static::wholePackageMix($get, $round()) !== null)
                // Left out when the form was filled: the default for the amount.
                ->afterStateHydrated(fn (Toggle $component, Get $get, mixed $state) => $component->state(
                    $state === null ? static::suggestsWholePackages($get, $round()) : (bool) $state,
                ))
                ->live()
                ->columnSpanFull(),
            Toggle::make('exact_only')
                ->label('Genau diese Menge')
                ->helperText(fn (): string => 'Geht ein Gebinde nicht auf, passt die Runde exakte Mengen um bis zu ±'.$round()?->quantity_tolerance_percent.' % an — deine bleibt dann, wie sie ist.')
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact
                    && ($round()?->quantity_tolerance_percent ?? 0) > 0
                    && ! static::takesWholePackages($get, $round()))
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => static::dropUnfittingPackSize($get, $set, $round()))
                ->columnSpanFull(),
        ];
    }

    /**
     * After the amount changed: whole packages as by default, and a chosen
     * pack size only as long as it still meets the wish.
     *
     * @param  (Closure(): ?Round)|null  $round
     */
    private static function afterAmountChanged(?Closure $round): Closure
    {
        return function (Get $get, Set $set) use ($round): void {
            $theRound = $round !== null ? $round() : null;

            if ($theRound !== null) {
                $set('whole_packages', static::suggestsWholePackages($get, $theRound));
            }

            static::dropUnfittingPackSize($get, $set, $theRound);
        };
    }

    private static function dropUnfittingPackSize(Get $get, Set $set, ?Round $round): void
    {
        $tierId = (int) $get('preferred_price_tier_id');

        if ($tierId > 0 && ! static::fittingPackSizes($get, $round)->contains('id', $tierId)) {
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
    private static function quantityInputs(?Closure $round): array
    {
        return [
            TextInput::make('exact_quantity')
                ->label('Exakte Menge')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($round))
                ->numeric()
                ->minValue(fn (Get $get): float => static::stepFor($get))
                ->step(fn (Get $get): float => static::stepFor($get))
                ->suffix(fn (Get $get): ?string => static::unitFor($get))
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact)
                ->required(fn (Get $get): bool => static::mode($get) === QuantityMode::Exact),
            TextInput::make('min_quantity')
                ->label('Mindestens')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($round))
                ->numeric()
                ->minValue(0)
                ->step(fn (Get $get): float => static::stepFor($get))
                ->suffix(fn (Get $get): ?string => static::unitFor($get))
                ->visible(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible)
                ->required(fn (Get $get): bool => static::mode($get) === QuantityMode::Flexible),
            TextInput::make('max_quantity')
                ->label('Höchstens')
                ->live(debounce: 600)
                ->afterStateUpdated(static::afterAmountChanged($round))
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
     * @param  (Closure(): ?Round)|null  $round  Its tolerance widens exact wishes.
     */
    public static function preferredTierField(?Closure $round = null): Select
    {
        return Select::make('preferred_price_tier_id')
            ->label('Packungsgröße')
            ->placeholder('Automatisch passend zur Menge')
            ->options(fn (Get $get): array => static::fittingPackSizes($get, $round ? $round() : null)
                ->mapWithKeys(fn (PriceTier $tier): array => [$tier->id => $tier->label.' · '.$tier->formattedPrice()])
                ->all())
            ->visible(fn (Get $get): bool => static::fittingPackSizes($get, $round ? $round() : null)->count() > 1)
            ->live()
            ->helperText('Jede Packung geht ganz an eine Person — welche Größe hättest du gern? Zur Wahl stehen die, die zu deiner Menge passen.')
            ->columnSpanFull();
    }

    /**
     * What the wish would probably cost — with the wishes of everybody else
     * in the round, updated while typing.
     *
     * @param  Closure(): ?Round  $round
     * @param  Closure(Get): ?int  $userId  Whose wish it is.
     */
    public static function estimateHint(Closure $round, Closure $userId): Text
    {
        return Text::make(function (Get $get) use ($round, $userId): string {
            $product = static::visibleProduct($get);
            [$min, $max] = static::wishedRange($get);
            $theRound = $round();
            $owner = $userId($get);
            $whole = static::takesWholePackages($get, $theRound);

            $tierId = $product?->isPortioned() ? null : (((int) $get('preferred_price_tier_id')) ?: null);

            $estimate = $product && $theRound && $owner && $max > 0
                ? app(PriceEstimator::class)->estimateWish($theRound, $product, $owner, $min, $max, $tierId, $whole)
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

            $tolerance = $theRound->quantity_tolerance_percent > 0 && static::mode($get) === QuantityMode::Exact && ! $whole && ! $get('exact_only')
                ? ' Geht ein Gebinde nicht auf, kann sich eine exakte Menge um bis zu ±'.$theRound->quantity_tolerance_percent.' % ändern.'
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
    private static function wholePackageMix(Get $get, ?Round $round): ?PackageMix
    {
        $product = static::visibleProduct($get);

        return $round !== null && $product !== null && static::mode($get) === QuantityMode::Exact
            ? app(WholePackageWish::class)->mixFor($round, $product, (float) $get('exact_quantity'))
            : null;
    }

    private static function suggestsWholePackages(Get $get, ?Round $round): bool
    {
        $product = static::visibleProduct($get);

        return $round !== null && $product !== null && static::mode($get) === QuantityMode::Exact
            && app(WholePackageWish::class)->isSuggested($round, $product, (float) $get('exact_quantity'));
    }

    private static function takesWholePackages(Get $get, ?Round $round): bool
    {
        return (bool) $get('whole_packages') && static::wholePackageMix($get, $round) !== null;
    }

    /**
     * E.g. "1 × 25 kg Sack, 1 × 5 kg abgepackt".
     */
    private static function describeWholePackages(Get $get, ?Round $round): string
    {
        return static::wholePackageMix($get, $round)?->describe() ?? '';
    }

    private static function wholePackagesHelp(Get $get, ?Round $round): string
    {
        $help = 'Du bekommst die Gebinde verschlossen, wie sie vom Lieferanten kommen, und zahlst genau ihren Preis — sonst wird deine Menge aus den Gebinden der Gruppe abgewogen.';
        $mix = static::wholePackageMix($get, $round);
        $product = static::visibleProduct($get);
        $wholePackages = app(WholePackageWish::class);
        $cheapest = $round !== null && $product !== null ? $wholePackages->cheapestOption($round, $product) : null;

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
    private static function fittingPackSizes(Get $get, ?Round $round): Collection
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
            ->filter(fn (PriceTier $tier): bool => $wish->isMetBy((float) $tier->package_amount, $round?->quantityTolerance() ?? 0.0))
            ->values();
    }
}
