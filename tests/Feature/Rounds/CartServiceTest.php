<?php

use App\Enums\ProductUnit;
use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Services\Rounds\CartService;
use App\Services\Rounds\WholePackageWish;
use Illuminate\Validation\ValidationException;

/**
 * Grünkern from the sack or repacked, weighed out in 100 g portions.
 */
function sackAndRepackedProduct(Group $group): Product
{
    $product = productWithTier($group, packageAmount: 25, priceCents: 9710, portion: 0.1);
    $product->priceTiers->first()->update(['label' => '25 kg Sack']);
    PriceTier::factory()->for($product)->package(10, 4269, '10 kg abgepackt')->create();

    return $product->load('priceTiers');
}

it('turns down amounts that are not whole portions', function (array $wish) {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $pesto = productWithTier($group, packageAmount: 6, priceCents: 1438, portion: 1);
    $pesto->update(['name' => 'Pesto Genovese', 'unit' => ProductUnit::Jar]);

    expect(fn () => app(CartService::class)->save($round, $anna, ['product_id' => $pesto->id, ...$wish]))
        ->toThrow(ValidationException::class, 'Pesto Genovese wird in Portionen zu 1 Glas verteilt — bitte ein Vielfaches davon angeben.');
    expect(CartItem::count())->toBe(0);
})->with([
    'half a jar' => [['quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1.5]],
    'up to two and a half jars' => [['quantity_mode' => QuantityMode::Flexible, 'min_quantity' => 1, 'max_quantity' => 2.5]],
]);

it('takes amounts in whole portions of any size', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $lupinelle = productWithTier($group, packageAmount: 2.8, priceCents: 2508, portion: 0.35);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $lupinelle->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1.05]);

    expect((float) $item->exact_quantity)->toBe(1.05);
});

it('takes any amount of a product that goes out in whole packages', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $spaghetti = productWithTier($group, packageAmount: 0.25, priceCents: 110, portion: null);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $spaghetti->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1.3]);

    expect((float) $item->exact_quantity)->toBe(1.3);
});

it('puts the product that was chosen into the cart of a curated round', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);
    $oil = productWithTier($group);
    $flour = productWithTier($group);
    $round->availableProducts()->attach([$flour->id, $rice->id]);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1]);

    expect($item->product_id)->toBe($rice->id)
        ->and($round->availableProductsForCart()->pluck('id')->sort()->values()->all())->toBe([$rice->id, $flour->id])
        ->and($oil->id)->not->toBeIn($round->availableProductsForCart()->pluck('id')->all());
});

it('takes an amount that fills the cheapest packages as whole packages by default', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $greenSpelt = sackAndRepackedProduct($group);
    $wish = fn (float $quantity): CartItem => app(CartService::class)->save($round, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => $quantity]);

    $sacks = $wish(50);

    expect($sacks->whole_packages)->toBeTrue()
        ->and($sacks->summary())->toBe('50 kg · ganz')
        ->and(app(WholePackageWish::class)->describe($round, $sacks))->toBe('2 × 25 kg Sack')
        ->and($wish(10)->whole_packages)->toBeFalse()
        ->and($wish(35)->whole_packages)->toBeFalse();
});

it('gives whole packages as asked for, in mixed sizes, too', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $greenSpelt = sackAndRepackedProduct($group);

    $asked = app(CartService::class)->save($round, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 35, 'whole_packages' => true]);

    expect($asked->whole_packages)->toBeTrue()
        ->and(app(WholePackageWish::class)->describe($round, $asked))->toBe('1 × 25 kg Sack, 1 × 10 kg abgepackt');

    $declined = app(CartService::class)->save($round, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 25, 'whole_packages' => false]);

    expect($declined->whole_packages)->toBeFalse();
});

it('turns down whole packages for an amount they do not fill', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $greenSpelt = sackAndRepackedProduct($group);

    expect(fn () => app(CartService::class)->save($round, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 12, 'whole_packages' => true]))
        ->toThrow(ValidationException::class, '12 kg passt nicht in ganze Gebinde — bitte eine Menge wählen, die sich genau aus Gebinden zusammensetzen lässt.');
});

it('weighs out ranges', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $greenSpelt = sackAndRepackedProduct($group);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Flexible, 'min_quantity' => 25, 'max_quantity' => 25, 'whole_packages' => true, 'exact_only' => true]);

    expect($item->whole_packages)->toBeFalse()
        ->and($item->exact_only)->toBeFalse();
});

it('keeps an exact amount from the tolerance until asked otherwise', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group, packageAmount: 25, priceCents: 5500, portion: 0.5);
    $wish = ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 3];

    expect(app(CartService::class)->save($round, $anna, [...$wish, 'exact_only' => true])->exact_only)->toBeTrue()
        ->and(app(CartService::class)->save($round, $anna, [...$wish, 'exact_quantity' => 4])->exact_only)->toBeTrue()
        ->and(app(CartService::class)->save($round, $anna, [...$wish, 'exact_only' => false])->exact_only)->toBeFalse();
});

it('turns down a pack size whole packages of which can not meet the wish', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $spaghetti = productWithTier($group, packageAmount: 0.25, priceCents: 110, portion: null);
    $bag = PriceTier::factory()->for($spaghetti)->package(2, 740, '2 kg Beutel')->create();
    $round->update(['quantity_tolerance_percent' => 20]);
    $wish = ['product_id' => $spaghetti->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1.8, 'preferred_price_tier_id' => $bag->id];

    expect(fn () => app(CartService::class)->save($round, $anna, ['product_id' => $spaghetti->id, 'quantity_mode' => QuantityMode::Flexible, 'min_quantity' => 0.25, 'max_quantity' => 0.5, 'preferred_price_tier_id' => $bag->id]))
        ->toThrow(ValidationException::class, '2 kg Beutel passt nicht zu 0,25–0,5 kg — bitte eine passende Packungsgröße wählen.')
        ->and(app(CartService::class)->save($round, $anna, $wish)->preferred_price_tier_id)->toBe($bag->id)
        ->and(fn () => app(CartService::class)->save($round, $anna, [...$wish, 'exact_only' => true]))
        ->toThrow(ValidationException::class, '2 kg Beutel passt nicht zu 1,8 kg — bitte eine passende Packungsgröße wählen.');
});
