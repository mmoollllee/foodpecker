<?php

use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Filament\Pages\MyCart;
use App\Filament\Pages\MyOrders;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Round;
use App\Models\User;
use App\Services\Catalog\CatalogLayout;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\CartService;
use App\Services\Rounds\OrderHistory;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(DemoSeeder::class);

    $this->tobias = User::where('email', 'tobias@foodpecker.test')->firstOrFail();
    $this->round = Round::where('title', 'Frühjahr-Bestellung 2026')->firstOrFail();
    $this->round->update(['phase' => 'shopping']);

    $this->actingAs($this->tobias);
    Filament::setTenant($this->round->group);
    Filament::setCurrentPanel('global');
    Filament::bootCurrentPanel();
});

it('speichert Artikel mit exakter Menge per Add-Modal', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->delete();

    Livewire::test(MyCart::class)
        ->mountAction('addItem')
        ->setActionData([
            'product_id' => $polenta->id,
            'quantity_mode' => QuantityMode::Exact->value,
            'exact_quantity' => 4.5,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $item = CartItem::where('round_id', $this->round->id)
        ->where('user_id', $this->tobias->id)
        ->where('product_id', $polenta->id)
        ->first();

    expect($item)->not->toBeNull();
    expect((float) $item->exact_quantity)->toBe(4.5);
    expect($item->quantity_mode)->toBe(QuantityMode::Exact);
});

it('speichert Artikel mit flexibler Spanne per Add-Modal', function () {
    $hafer = Product::where('name', 'Bio Haferflocken kernig')->firstOrFail();
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $hafer->id)->delete();

    Livewire::test(MyCart::class)
        ->mountAction('addItem')
        ->setActionData([
            'product_id' => $hafer->id,
            'quantity_mode' => QuantityMode::Flexible->value,
            'min_quantity' => 3,
            'max_quantity' => 8,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $item = CartItem::where('round_id', $this->round->id)
        ->where('user_id', $this->tobias->id)
        ->where('product_id', $hafer->id)
        ->first();

    expect($item)->not->toBeNull();
    expect((float) $item->min_quantity)->toBe(3.0);
    expect((float) $item->max_quantity)->toBe(8.0);
    expect($item->quantity_mode)->toBe(QuantityMode::Flexible);
});

it('zeigt Validierungsfehler, wenn quantity_mode=exact aber exact_quantity leer ist', function () {
    $reis = Product::where('name', 'Bio Basmati Reis')->firstOrFail();

    Livewire::test(MyCart::class)
        ->mountAction('addItem')
        ->setActionData([
            'product_id' => $reis->id,
            'quantity_mode' => QuantityMode::Exact->value,
            // exact_quantity bewusst leer
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['exact_quantity']);
});

it('suggests what somebody received in the last completed round', function () {
    // Filament would assign new rounds to the demo group booted in beforeEach().
    Filament::setTenant(null);

    ['group' => $group, 'round' => $previous, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $rice = productWithTier($group, packageAmount: 10, priceCents: 2800);
    CartItem::factory()->for($previous)->exact(10)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    $proposal = app(ProposalBuilder::class)->createFromCarts($previous, $lead, ['title' => 'P']);
    $workflow = app(ProposalWorkflow::class);
    $workflow->publish($proposal, $lead);
    $previous->update(['phase' => RoundPhase::Finalizing]);
    $workflow->vote($proposal->items()->first(), $anna, VoteValue::Up);
    $workflow->choose($proposal->fresh(), $lead);
    $previous->update(['phase' => RoundPhase::Completed]);

    $current = Round::factory()->for($group)->create(['lead_user_id' => $lead->id]);
    actingInGroup($anna, $group);

    Livewire::test(MyCart::class)
        ->assertSee('Letztes Mal ('.$previous->title.') hast du bekommen')
        ->callAction('copyPreviousOrder')
        ->assertNotified('1 Artikel übernommen.');

    expect((float) $current->cartItems()->where('user_id', $anna->id)->value('exact_quantity'))->toBe(10.0);
});

it('copies last time\'s amounts in whole portions of today\'s product', function () {
    Filament::setTenant(null);

    ['group' => $group, 'round' => $previous, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $pesto = productWithTier($group, packageAmount: 6, priceCents: 1438, portion: 1);
    CartItem::factory()->for($previous)->exact(1.5)->create(['user_id' => $anna->id, 'product_id' => $pesto->id]);

    $proposal = app(ProposalBuilder::class)->createFromCarts($previous, $lead, ['title' => 'P']);
    $workflow = app(ProposalWorkflow::class);
    $workflow->publish($proposal, $lead);
    $previous->update(['phase' => RoundPhase::Finalizing]);
    $workflow->vote($proposal->items()->first(), $anna, VoteValue::Up);
    $workflow->choose($proposal->fresh(), $lead);
    $previous->update(['phase' => RoundPhase::Completed]);

    $current = Round::factory()->for($group)->create(['lead_user_id' => $lead->id]);
    actingInGroup($anna, $group);

    Livewire::test(MyCart::class)
        ->callAction('copyPreviousOrder')
        ->assertNotified('1 Artikel übernommen.');

    expect((float) $current->cartItems()->where('user_id', $anna->id)->value('exact_quantity'))->toBe(2.0);
});

it('does not let people change the cart items of others', function () {
    $saraItem = CartItem::where('round_id', $this->round->id)
        ->where('user_id', User::where('email', 'sara@foodpecker.test')->value('id'))
        ->firstOrFail();

    Livewire::test(MyCart::class)
        ->assertActionHidden(TestAction::make('removeItem')->arguments(['item' => $saraItem->id]))
        ->call('mountAction', 'removeItem', ['item' => $saraItem->id])
        ->call('callMountedAction');

    expect($saraItem->fresh())->not->toBeNull();
});

it('keeps new people out once the round is full — their cart waits for the next round', function () {
    Filament::setTenant(null);

    ['group' => $group, 'round' => $round, 'members' => [$anna, $ben]] = roundScenario(2);
    $round->update(['max_participants' => 3]);

    $late = User::factory()->create();
    $group->members()->attach($late->id, ['role' => 'participant']);

    actingInGroup($late, $group);

    Livewire::test(MyCart::class)
        ->assertSee('Die Runde ist voll (maximal 3 Teilnehmer).')
        ->callAction(TestAction::make('addItem')->arguments(['product' => productWithTier($group)->id]), data: ['quantity_mode' => 'exact', 'exact_quantity' => 1])
        ->assertNotified('Im Warenkorb für die nächste Runde.');

    expect($round->cartItems()->where('user_id', $late->id)->exists())->toBeFalse();
    expect(fn () => app(CartService::class)->save($round, $late, [
        'product_id' => productWithTier($group)->id,
        'quantity_mode' => 'exact',
        'exact_quantity' => 1,
    ]))->toThrow(ValidationException::class, 'Die Runde ist voll (maximal 3 Teilnehmer).');
});

it('keeps the own cart visible but read-only once shopping is over', function () {
    $this->round->update(['phase' => RoundPhase::Finalizing]);
    $item = CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->with('product')->firstOrFail();

    Livewire::test(MyCart::class)
        ->assertSee(['Der Einkauf ist vorbei', 'Was du jetzt in den Warenkorb legst, kommt in die nächste Runde — was schon in dieser Runde liegt, erst wenn die Bestellung steht.'])
        ->assertSee($item->product->name)
        ->assertActionHidden(TestAction::make('editItem')->arguments(['item' => $item->id]))
        ->assertActionHidden(TestAction::make('removeItem')->arguments(['item' => $item->id]));
});

it('says so while no round is running', function () {
    Round::query()->update(['phase' => RoundPhase::Completed]);

    Livewire::test(MyCart::class)
        ->assertSee(['Gerade läuft keine Bestellrunde.', 'Sortiment der Gruppe'])
        ->assertActionVisible('addItem');
});

it('lists the own past orders with frozen prices', function () {
    $marie = User::where('email', 'marie@foodpecker.test')->firstOrFail();
    $completed = Round::where('title', 'Spätsommer-Bestellung 2025')->firstOrFail();
    actingInGroup($marie, $completed->group);

    $orders = app(OrderHistory::class)->ordersFor($marie, $completed->group);

    expect($orders->pluck('round.id'))->toContain($completed->id);

    Livewire::test(MyOrders::class)
        ->assertSee('Spätsommer-Bestellung 2025')
        ->assertSee('Bio Dinkelmehl Type 630')
        ->assertSee('Bezahlt');
});

it('shows what the cart will probably cost', function () {
    Livewire::test(MyCart::class)
        ->assertSee('Voraussichtlich gesamt')
        ->assertSee('der Versand kommt nach den Rückmeldungen der Lieferanten dazu');
});

it('prices the wish while it is typed in', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();

    Livewire::test(MyCart::class)
        ->mountAction('addItem', ['product' => $polenta->id])
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 5])
        ->assertMountedActionModalSee('Voraussichtlich');
});

it('lists the products of the round to browse and filters them', function () {
    Livewire::test(MyCart::class)
        ->assertSee('Sortiment dieser Runde')
        ->assertSee('Bio Polenta grob')
        ->assertSee('Spirelli aus Hartweizen')
        ->set('search', 'polenta')
        ->assertSee('Bio Polenta grob')
        ->assertDontSee('Spirelli aus Hartweizen');
});

it('groups the cart and the products of the round by supplier unless that is switched off', function () {
    $suppliers = CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->with('product')->get()->pluck('product.supplier_id')->unique();
    expect($suppliers->count())->toBeGreaterThan(1);

    Livewire::test(MyCart::class)
        ->assertViewHas('catalog', fn (Collection $catalog): bool => $catalog->count() > 1
            && $catalog->every(fn (array $section): bool => $section['categories']->flatten(1)->every(
                fn (Product $product): bool => $product->supplier_id === $section['supplier']->id,
            )))
        ->assertViewHas('itemSections', fn (Collection $sections): bool => $sections->count() === $suppliers->count()
            && $sections->every(fn (array $section): bool => $section['items']->every(
                fn (CartItem $item): bool => $item->product->supplier_id === $section['supplier']->id,
            )))
        ->assertSeeHtml(['Nach Lieferant gruppieren', 'scope="rowgroup"'])
        ->assertDontSeeHtml('<th class="px-3 py-2 font-semibold">Lieferant</th>')
        ->set('bySupplier', false)
        ->assertViewHas('catalog', fn (Collection $catalog): bool => $catalog->count() === 1 && $catalog->first()['supplier'] === null)
        ->assertViewHas('itemSections', fn (Collection $sections): bool => $sections->count() === 1 && $sections->first()['supplier'] === null)
        ->assertDontSeeHtml('scope="rowgroup"')
        ->assertSeeHtml('<th class="px-3 py-2 font-semibold">Lieferant</th>');

    expect(app(CatalogLayout::class)->groupsBySupplier())->toBeFalse();

    Livewire::test(MyCart::class)->assertSet('bySupplier', false);
});

it('groups what waits for the next round by supplier', function () {
    Round::query()->update(['phase' => RoundPhase::Completed]);
    [$first, $second] = Product::visibleTo($this->round->group)->with('supplier')->get()->unique('supplier_id')->take(2)->values()->all();
    CartItem::factory()->forNextRound($this->round->group)->exact(2)->create(['user_id' => $this->tobias->id, 'product_id' => $first->id]);
    CartItem::factory()->forNextRound($this->round->group)->exact(2)->create(['user_id' => $this->tobias->id, 'product_id' => $second->id]);

    Livewire::test(MyCart::class)
        ->assertViewHas('nextItemSections', fn (Collection $sections): bool => $sections->pluck('supplier.id')->sort()->values()->all() === collect([$first->supplier_id, $second->supplier_id])->sort()->values()->all())
        ->assertSeeHtml('scope="rowgroup"')
        ->assertSee([$first->supplier->name, $second->supplier->name]);
});

it('suggests whole sacks for an amount that fills the cheapest ones', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->delete();

    Livewire::test(MyCart::class)
        ->mountAction('addItem', ['product' => $polenta->id])
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 25])
        ->assertActionDataSet(['whole_packages' => true])
        ->assertMountedActionModalSee('Ganz und ungeöffnet: 1 × 25 kg Sack')
        ->setActionData(['exact_quantity' => 35])
        ->assertActionDataSet(['whole_packages' => false])
        ->assertMountedActionModalSee(['Ganz und ungeöffnet: 1 × 25 kg Sack, 1 × 10 kg Sack', 'Das kostet mehr: 2,40 €/kg statt 2,32 €/kg (25 kg Sack).'])
        ->setActionData(['whole_packages' => true])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->value('whole_packages'))->toBeTrue();
});

it('asks for exactly this amount only in rounds that adjust amounts', function () {
    $polenta = CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)
        ->whereRelation('product', 'name', 'Bio Polenta grob')
        ->sole();

    Livewire::test(MyCart::class)
        ->mountAction('editItem', ['item' => $polenta->id])
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 3])
        ->assertFormFieldHidden('exact_only')
        ->assertFormFieldHidden('whole_packages');

    $this->round->update(['quantity_tolerance_percent' => 20]);

    Livewire::test(MyCart::class)
        ->mountAction('editItem', ['item' => $polenta->id])
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 3, 'exact_only' => true])
        ->assertFormFieldVisible('exact_only')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($polenta->fresh()->exact_only)->toBeTrue();
});

it('keeps the choice of whole packages when a wish is changed', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();
    $item = app(CartService::class)->save($this->round, $this->tobias, ['product_id' => $polenta->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 25, 'whole_packages' => false]);

    Livewire::test(MyCart::class)
        ->mountAction('editItem', ['item' => $item->id])
        ->assertActionDataSet(['whole_packages' => false, 'exact_quantity' => 25]);
});

it('offers only pack sizes that meet the wish', function () {
    $spaghetti = Product::where('name', 'Spaghetti N. 5 (Bronzeziehung)')->with('priceTiers')->firstOrFail();
    $bag = $spaghetti->priceTiers->firstWhere('label', '2 kg Beutel');

    Livewire::test(MyCart::class)
        ->mountAction('addItem', ['product' => $spaghetti->id])
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 2])
        ->assertFormFieldVisible('preferred_price_tier_id')
        ->setActionData(['preferred_price_tier_id' => $bag->id])
        ->setActionData(['quantity_mode' => QuantityMode::Flexible->value, 'min_quantity' => 0.25, 'max_quantity' => 0.5])
        ->assertActionDataSet(['preferred_price_tier_id' => null])
        ->assertFormFieldHidden('preferred_price_tier_id');
});

it('puts things into the cart for the next round while no round is running', function () {
    Round::query()->update(['phase' => RoundPhase::Completed]);
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();

    Livewire::test(MyCart::class)
        ->assertSee('Gerade läuft keine Bestellrunde.')
        ->mountAction('addItem', ['product' => $polenta->id])
        ->assertMountedActionModalSee('Kommt in die nächste Runde.')
        ->setActionData(['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 2])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Im Warenkorb für die nächste Runde.')
        ->assertSee(['Für die nächste Runde', 'Im Korb: 2 kg']);

    $item = $this->round->group->nextRoundItems()->where('user_id', $this->tobias->id)->sole();

    expect($item->product_id)->toBe($polenta->id)
        ->and($item->summary())->toBe('2 kg');
});

it('keeps for the next round what the round that is shopping does not sell', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->delete();
    $this->round->availableProducts()->sync([Product::where('name', 'Spirelli aus Hartweizen')->value('id')]);

    Livewire::test(MyCart::class)
        ->callAction(TestAction::make('addItem')->arguments(['product' => $polenta->id]), data: ['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 2])
        ->assertHasNoActionErrors()
        ->assertNotified('Im Warenkorb für die nächste Runde.')
        ->assertSee(['Für die nächste Runde', 'Nicht im Sortiment dieser Runde.']);

    expect($this->round->group->nextRoundItems()->where('user_id', $this->tobias->id)->sole()->product_id)->toBe($polenta->id);
});

it('offers every product only once — what is in the cart is changed there', function (RoundPhase $phase, string $label) {
    $this->round->update(['phase' => $phase]);
    $polenta = CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)
        ->whereRelation('product', 'name', 'Bio Polenta grob')
        ->sole();

    Livewire::test(MyCart::class)
        ->assertSee(str_replace(':title', $this->round->title, $label).': '.$polenta->summary())
        ->callAction(TestAction::make('addItem')->arguments(['product' => $polenta->product_id]), data: ['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 2])
        ->assertHasActionErrors(['product_id']);

    expect(app(CartService::class)->cartOf($this->round->group, $this->tobias)->where('product_id', $polenta->product_id)->sole()->is($polenta))->toBeTrue();
})->with([
    'while shopping' => [RoundPhase::Shopping, 'Im Korb'],
    // Until the order is chosen, the round can go back to shopping.
    'until the order is chosen' => [RoundPhase::Finalizing, 'In „:title“'],
]);

it('moves a wish for the next round into the round that is shopping once it is changed to fit', function () {
    $polenta = Product::where('name', 'Bio Polenta grob')->firstOrFail();
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->delete();
    $waiting = CartItem::factory()->forNextRound($this->round->group)->exact(1.25)->create(['user_id' => $this->tobias->id, 'product_id' => $polenta->id]);

    Livewire::test(MyCart::class)
        ->assertSee('Bio Polenta grob wird in Portionen zu 0,5 kg verteilt — bitte ein Vielfaches davon angeben.')
        ->callAction(TestAction::make('editItem')->arguments(['item' => $waiting->id]), data: ['quantity_mode' => QuantityMode::Exact->value, 'exact_quantity' => 1.5])
        ->assertHasNoActionErrors()
        ->assertNotified('Im Warenkorb für „'.$this->round->title.'“.');

    expect(CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->where('product_id', $polenta->id)->sole()->summary())->toBe('1,5 kg');
    $this->assertModelMissing($waiting);
});

it('asks to check what the round took over until everything is fine', function () {
    $item = CartItem::where('round_id', $this->round->id)->where('user_id', $this->tobias->id)->firstOrFail();
    $item->update(['carried_over_at' => now()]);

    Livewire::test(MyCart::class)
        ->assertSee('„'.$this->round->title.'“ hat 1 Artikel aus deinem Warenkorb übernommen.')
        ->callAction('confirmCarriedOver')
        ->assertDontSee('aus deinem Warenkorb übernommen');

    expect($item->fresh()->isCarriedOver())->toBeFalse();
});

it('does not let people change or remove what others have in their carts for the next round', function () {
    $sara = User::where('email', 'sara@foodpecker.test')->firstOrFail();
    $sarasWish = CartItem::factory()->forNextRound($this->round->group)->exact(2)->create(['user_id' => $sara->id, 'product_id' => Product::where('name', 'Bio Polenta grob')->value('id')]);

    Livewire::test(MyCart::class)
        ->assertActionHidden(TestAction::make('editItem')->arguments(['item' => $sarasWish->id]))
        ->assertActionHidden(TestAction::make('removeItem')->arguments(['item' => $sarasWish->id]))
        ->call('mountAction', 'removeItem', ['item' => $sarasWish->id])
        ->call('callMountedAction');

    $this->assertModelExists($sarasWish);
});
