<?php

use App\Enums\ProductUnit;
use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\User;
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

it('keeps a wish for the next round without a round and changes it when it is put in again', function () {
    ['group' => $group, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    $rice = productWithTier($group);
    $wish = ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5];

    app(CartService::class)->saveForNextRound($group, $anna, $wish);
    $item = app(CartService::class)->saveForNextRound($group, $anna, [...$wish, 'exact_quantity' => 7.5]);

    expect($group->nextRoundItems()->sole()->is($item))->toBeTrue()
        ->and($item->round_id)->toBeNull()
        ->and($item->summary())->toBe('7,5 kg');
});

it('keeps wishes for the next round only for members of the group', function () {
    ['group' => $group] = roundScenario(1, RoundPhase::Completed);

    expect(fn () => app(CartService::class)->saveForNextRound($group, User::factory()->create(), ['product_id' => productWithTier($group)->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5]))
        ->toThrow(ValidationException::class, 'Nur Mitglieder der Gruppe können etwas in den Warenkorb legen.');
    expect(CartItem::count())->toBe(0);
});

it('keeps wishes for the next round only for products the group can see', function () {
    ['group' => $group, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    $otherGroupsRice = productWithTier(Group::factory()->create());

    expect(fn () => app(CartService::class)->saveForNextRound($group, $anna, ['product_id' => $otherGroupsRice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5]))
        ->toThrow(ValidationException::class, 'Dieses Produkt gibt es in der Gruppe nicht.');
    expect(CartItem::count())->toBe(0);
});

it('keeps the cheapest whole packages unopened by default for the next round, with the list prices', function () {
    ['group' => $group, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    $greenSpelt = sackAndRepackedProduct($group);

    $item = app(CartService::class)->saveForNextRound($group, $anna, ['product_id' => $greenSpelt->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 25]);

    expect($item->summary())->toBe('25 kg · ganz')
        ->and(app(WholePackageWish::class)->describe($group, $item))->toBe('1 × 25 kg Sack');
});

it('keeps a pack size for the next round only when it meets the wish exactly — the tolerance comes with the round', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    $spaghetti = productWithTier($group, packageAmount: 0.25, priceCents: 110, portion: null);
    $bag = PriceTier::factory()->for($spaghetti)->package(2, 740, '2 kg Beutel')->create();
    $round->update(['quantity_tolerance_percent' => 20]);

    expect(fn () => app(CartService::class)->saveForNextRound($group, $anna, ['product_id' => $spaghetti->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 1.8, 'preferred_price_tier_id' => $bag->id]))
        ->toThrow(ValidationException::class, '2 kg Beutel passt nicht zu 1,8 kg — bitte eine passende Packungsgröße wählen.');
});

it('lets only the owner remove a wish for the next round, with or without a round', function () {
    ['group' => $group, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    $item = CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => productWithTier($group)->id]);

    expect(fn () => app(CartService::class)->remove($item, $lead))
        ->toThrow(ValidationException::class, 'Du kannst nur deine eigenen Artikel entfernen.');
    $this->assertModelExists($item);

    app(CartService::class)->remove($item, $anna);

    $this->assertModelMissing($item);
});

it('stops flagging a carried-over wish once it was changed', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id, 'carried_over_at' => now()]);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 4]);

    expect($item->isCarriedOver())->toBeFalse();
});

it('keeps flagging a carried-over wish that somebody else changed', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id, 'carried_over_at' => now()]);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 4], by: $lead);

    expect($item->isCarriedOver())->toBeTrue()
        ->and($item->summary())->toBe('4 kg');
});

it('marks everything carried over into the own cart as looked at', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna, $ben]] = roundScenario(2, RoundPhase::Shopping);
    $rice = productWithTier($group);
    $oil = productWithTier($group);
    $annasRice = CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id, 'carried_over_at' => now()]);
    $annasOil = CartItem::factory()->for($round)->exact(1)->create(['user_id' => $anna->id, 'product_id' => $oil->id, 'carried_over_at' => now()]);
    $bensRice = CartItem::factory()->for($round)->exact(5)->create(['user_id' => $ben->id, 'product_id' => $rice->id, 'carried_over_at' => now()]);

    $marked = app(CartService::class)->markReviewed($round, $anna);

    expect($marked)->toBe(2)
        ->and($annasRice->fresh()->isCarriedOver())->toBeFalse()
        ->and($annasOil->fresh()->isCarriedOver())->toBeFalse()
        ->and($bensRice->fresh()->isCarriedOver())->toBeTrue();
});

it('puts a wish into the round that is shopping when the round sells the product', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);

    $item = app(CartService::class)->put($group, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5]);

    expect($item->round_id)->toBe($round->id)
        ->and($group->nextRoundItems()->exists())->toBeFalse();
});

it('keeps a wish for the next round when no round can take it', function (RoundPhase $phase, bool $sold) {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, $phase);
    $rice = productWithTier($group);
    $round->availableProducts()->attach($sold ? $rice->id : productWithTier($group)->id);

    $item = app(CartService::class)->put($group, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5]);

    expect($item->isForNextRound())->toBeTrue()
        ->and($round->cartItems()->exists())->toBeFalse();
})->with([
    'the round does not sell it' => [RoundPhase::Shopping, false],
    'shopping is over' => [RoundPhase::Negotiating, true],
    'no round is running' => [RoundPhase::Completed, true],
]);

it('moves a wish for the next round into the round once it fits', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $beans = productWithTier($group, portion: 1);
    $waiting = CartItem::factory()->forNextRound($group)->exact(1.5)->create(['user_id' => $anna->id, 'product_id' => $beans->id]);

    $item = app(CartService::class)->put($group, $anna, ['quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 2], $waiting);

    expect($item->round_id)->toBe($round->id)
        ->and($item->summary())->toBe('2 kg');
    $this->assertModelMissing($waiting);
});

it('refuses a product that is in the cart already, in the round or waiting for the next one', function (bool $inRound) {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);
    $inRound
        ? CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id])
        : CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    expect(fn () => app(CartService::class)->put($group, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 3]))
        ->toThrow(ValidationException::class, '„'.$rice->name.'“ ist schon in deinem Warenkorb — ändere es dort.');
    expect(CartItem::where('product_id', $rice->id)->sole()->summary())->toBe('5 kg');
})->with([
    'in the round' => true,
    'for the next round' => false,
]);

it('keeps a product of the round out of the cart for the next round until the order is chosen', function (RoundPhase $phase, bool $refused) {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, $phase);
    $rice = productWithTier($group);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    $put = fn () => app(CartService::class)->put($group, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 3]);

    $refused
        ? expect($put)->toThrow(ValidationException::class, '„'.$rice->name.'“ liegt schon in deinem Warenkorb für „'.$round->title.'“. Für die nächste Runde kannst du es hineinlegen, sobald die Bestellung steht.')
        : expect($put()->isForNextRound())->toBeTrue();
})->with([
    'negotiating' => [RoundPhase::Negotiating, true],
    'finalizing' => [RoundPhase::Finalizing, true],
    'payment' => [RoundPhase::Payment, false],
]);

it('moves the owner\'s wish for the next round into the round when the lead puts the product there', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $rice = productWithTier($group);
    $waiting = CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    $item = app(CartService::class)->save($round, $anna, ['product_id' => $rice->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 3], by: $lead);

    expect($item->summary())->toBe('3 kg')
        ->and($item->isCarriedOver())->toBeTrue();
    $this->assertModelMissing($waiting);
});

it('changes only the own items', function () {
    ['group' => $group, 'members' => [$anna, $ben]] = roundScenario(2, RoundPhase::Completed);
    $annasWish = CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => productWithTier($group)->id]);

    expect(fn () => app(CartService::class)->put($group, $ben, ['quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 3], $annasWish))
        ->toThrow(ValidationException::class, 'Du kannst nur deine eigenen Artikel ändern.');
    expect($annasWish->fresh()->summary())->toBe('2 kg');
});
