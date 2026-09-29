<?php

use App\Enums\GroupRole;
use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Enums\SupplierMailType;
use App\Enums\Visibility;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Models\CartItem;
use App\Models\PriceObservation;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\User;
use App\Services\Groups\GroupPackages;
use App\Services\Notifications\SupplierMailComposer;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Rounds\CartService;
use App\Services\Rounds\SupplierFeedback;
use Filament\Forms\Components\Repeater;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Rule: a group can arrange its own package sizes with a supplier — the
 * catalog stays the same for everybody, and nobody else sees or orders
 * them.
 */
beforeEach(function () {
    ['group' => $this->coop, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna]] = roundScenario(1, RoundPhase::Negotiating);
    ['group' => $this->other, 'round' => $this->otherRound, 'lead' => $this->otherLead, 'members' => [$this->ben]] = roundScenario(1, RoundPhase::Negotiating);

    // A catalog product another group looks after: a 25 kg sack, repacked into 5 kg bags.
    $this->seeds = productWithTier($this->other, packageAmount: 25, priceCents: 5000, portion: 0.5);
    $this->seeds->update(['visibility' => Visibility::Public, 'name' => 'Sonnenblumenkerne']);
    $this->seeds->supplier->update(['visibility' => Visibility::Public]);
    PriceTier::factory()->for($this->seeds)->package(5, 1300, '5 kg abgepackt')->create(['sort_order' => 2]);
});

function arrangeBags(Product $product, $group, User $by): PriceTier
{
    app(GroupPackages::class)->save($product, $group, $by, [['label' => '2,5 kg abgepackt', 'package_amount' => 2.5, 'price_cents' => 700]]);

    return PriceTier::where('group_id', $group->id)->sole();
}

it('keeps the sizes a group arranged with a supplier to itself', function () {
    $undoRepeaterFake = Repeater::fake();
    actingInGroup($this->lead, $this->coop);

    Livewire::test(ViewProduct::class, ['record' => $this->seeds->id])
        ->callAction('ownPackages', data: ['packages' => [['label' => '2,5 kg abgepackt', 'package_amount' => 2.5, 'price_cents' => '7,00', 'min_order_packages' => 1]]])
        ->assertNotified('Gespeichert.')
        ->assertSee(['2,5 kg abgepackt', 'nur eure Gruppe']);

    $undoRepeaterFake();

    expect(PriceTier::where('group_id', $this->coop->id)->sole())->product_id->toBe($this->seeds->id)->price_cents->toBe(700)
        ->and($this->seeds->priceTiers()->pluck('label')->all())->toBe(['25 kg', '5 kg abgepackt'])
        ->and($this->seeds->activities()->where('action', 'tier_changed')->get()->pluck('properties.label')->all())->not->toContain('2,5 kg abgepackt');

    actingInGroup($this->otherLead, $this->other);

    Livewire::test(ViewProduct::class, ['record' => $this->seeds->id])
        ->assertDontSee('2,5 kg abgepackt');
});

it('changes only the group\'s own sizes, whatever the form sends', function () {
    $bags = arrangeBags($this->seeds, $this->coop, $this->lead);
    $sack = $this->seeds->priceTiers->first();

    app(GroupPackages::class)->save($this->seeds, $this->other, $this->otherLead, [
        ['id' => $bags->id, 'label' => 'Übernommen', 'package_amount' => 1, 'price_cents' => 1],
        ['id' => $sack->id, 'label' => '1 kg Tüte', 'package_amount' => 1, 'price_cents' => 300],
    ]);
    app(GroupPackages::class)->save($this->seeds, $this->coop, $this->lead, []);

    expect($bags->fresh())->toBeNull()
        ->and($sack->fresh()->label)->toBe('25 kg')
        ->and(PriceTier::where('group_id', $this->other->id)->pluck('label')->all())->toBe(['Übernommen', '1 kg Tüte']);
});

it('keeps participants from changing the group\'s own sizes', function () {
    actingInGroup($this->anna, $this->coop);

    Livewire::test(ViewProduct::class, ['record' => $this->seeds->id])
        ->assertActionHidden('ownPackages');

    expect(fn () => arrangeBags($this->seeds, $this->coop, $this->anna))
        ->toThrow(ValidationException::class, 'Eigene Gebinde pflegen Owner und Moderatoren der Gruppe.');
});

it('orders a size only the group arranged with the supplier', function () {
    arrangeBags($this->seeds, $this->coop, $this->lead);
    CartItem::factory()->for($this->round)->exact(7.5)->create(['user_id' => $this->anna->id, 'product_id' => $this->seeds->id]);
    CartItem::factory()->for($this->otherRound)->exact(7.5)->create(['user_id' => $this->ben->id, 'product_id' => $this->seeds->id]);

    $coopItem = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->with('packages')->sole();
    $otherItem = app(ProposalBuilder::class)->createFromCarts($this->otherRound, $this->otherLead, ['title' => 'P'])->items()->with('packages')->sole();

    expect($coopItem->describePackages())->toBe('1 × 5 kg abgepackt, 1 × 2,5 kg abgepackt')
        ->and($coopItem->overhang())->toBe(0.0)
        ->and($otherItem->describePackages())->toBe('2 × 5 kg abgepackt')
        ->and($otherItem->overhang())->toBe(2.5);
});

it('asks the supplier about the group\'s own size — only for the group', function () {
    arrangeBags($this->seeds, $this->coop, $this->lead);
    CartItem::factory()->for($this->round)->exact(7.5)->create(['user_id' => $this->anna->id, 'product_id' => $this->seeds->id]);
    CartItem::factory()->for($this->otherRound)->exact(7.5)->create(['user_id' => $this->ben->id, 'product_id' => $this->seeds->id]);
    $inquiry = fn ($round, User $lead): string => app(SupplierMailComposer::class)->compose($round, $this->seeds->supplier, SupplierMailType::PriceInquiry, $lead)['body'];

    expect(app(SupplierFeedback::class)->packagesFor($this->round, $this->seeds->supplier)->pluck('label')->all())->toBe(['25 kg', '5 kg abgepackt', '2,5 kg abgepackt'])
        ->and(app(SupplierFeedback::class)->packagesFor($this->otherRound, $this->seeds->supplier)->pluck('label')->all())->toBe(['25 kg', '5 kg abgepackt'])
        ->and($inquiry($this->round, $this->lead))->toContain('Gebinde: 25 kg, 5 kg abgepackt, 2,5 kg abgepackt')
        ->and($inquiry($this->otherRound, $this->otherLead))->not->toContain('2,5 kg abgepackt');
});

it('never lets a group order another group\'s size', function () {
    $pasta = productWithTier($this->other, packageAmount: 0.5, priceCents: 200, portion: null);
    $pasta->update(['visibility' => Visibility::Public]);
    $pasta->supplier->update(['visibility' => Visibility::Public]);
    app(GroupPackages::class)->save($pasta, $this->coop, $this->lead, [['label' => '5 kg Beutel', 'package_amount' => 5, 'price_cents' => 1500]]);
    $bag = PriceTier::where('group_id', $this->coop->id)->sole();
    $this->round->update(['phase' => RoundPhase::Shopping]);
    $this->otherRound->update(['phase' => RoundPhase::Shopping]);
    $wish = ['product_id' => $pasta->id, 'quantity_mode' => QuantityMode::Exact, 'exact_quantity' => 5, 'preferred_price_tier_id' => $bag->id];

    expect(app(CartService::class)->save($this->round, $this->anna, $wish)->preferred_price_tier_id)->toBe($bag->id)
        ->and(app(CartService::class)->save($this->otherRound, $this->ben, $wish)->preferred_price_tier_id)->toBeNull();
});

it('never lets a group fix another group\'s size in its order', function () {
    $bags = arrangeBags($this->seeds, $this->coop, $this->lead);
    CartItem::factory()->for($this->otherRound)->exact(7.5)->create(['user_id' => $this->ben->id, 'product_id' => $this->seeds->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->otherRound, $this->otherLead, ['title' => 'P'])->items()->sole();

    expect(fn () => app(ProposalBuilder::class)->setPackageCounts($item, [$bags->id => 3]))
        ->toThrow(ValidationException::class, 'Bitte mindestens ein Gebinde bestellen.');
});

it('keeps what a group paid for its own size from other groups', function () {
    $bags = arrangeBags($this->seeds, $this->coop, $this->lead);
    PriceObservation::create(['product_id' => $this->seeds->id, 'price_tier_id' => $bags->id, 'round_id' => $this->round->id, 'group_id' => $this->coop->id, 'observed_price_cents' => 700, 'package_amount' => 2.5, 'observed_on' => now()]);

    expect($this->seeds->recentPriceObservations($this->coop))->toHaveCount(1)
        ->and($this->seeds->recentPriceObservations($this->other))->toBeEmpty();
});

it('lets moderators look after the group\'s own sizes as well', function () {
    $moderator = User::factory()->create();
    $this->coop->members()->attach($moderator->id, ['role' => GroupRole::Moderator->value, 'joined_at' => now()]);

    expect(arrangeBags($this->seeds, $this->coop, $moderator)->label)->toBe('2,5 kg abgepackt');
});
