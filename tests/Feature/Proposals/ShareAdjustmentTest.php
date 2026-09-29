<?php

use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ShareAdjustment;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    ['group' => $this->group, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna, $this->ben]] = roundScenario(2, RoundPhase::Negotiating);
    $this->rice = productWithTier($this->group, packageAmount: 10, priceCents: 3000);
    $this->adjustment = app(ShareAdjustment::class);
});

it('lets somebody take the rest of a package, even without a wish for the product', function () {
    CartItem::factory()->for($this->round)->exact(7)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->firstOrFail();

    $item = $this->adjustment->adjust($item, $this->ben, 3);
    $ben = $item->allocations->firstWhere('user_id', $this->ben->id);

    expect($item->overhang())->toBe(0.0)
        ->and((float) $ben->quantity)->toBe(3.0)
        ->and($ben->isSelfAdjusted())->toBeTrue()
        ->and($this->round->activities()->where('action', 'share_adjusted')->sole()->describeAction())->toBe($this->ben->fullName().' nimmt '.$this->rice->name.': 3 kg');
});

it('lets somebody give back so that fewer packages are needed', function () {
    CartItem::factory()->for($this->round)->exact(6)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $this->rice->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->firstOrFail();

    $item = $this->adjustment->adjust($item, $this->ben, 4);

    expect($item->describePackages())->toBe('1 × 10 kg')
        ->and($item->overhang())->toBe(0.0);
});

it('turns down a change that makes the packages add up worse', function () {
    CartItem::factory()->for($this->round)->exact(7)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->firstOrFail();

    expect(fn () => $this->adjustment->adjust($item, $this->anna, 6))
        ->toThrow(ValidationException::class, 'So gehen die Gebinde nicht besser auf — es fehlen oder bleiben dann 4 kg statt 3 kg.');

    expect((float) $item->fresh()->allocations->firstWhere('user_id', $this->anna->id)->quantity)->toBe(7.0);
});

it('lets people take back what they changed themselves', function () {
    CartItem::factory()->for($this->round)->exact(7)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->firstOrFail();
    $this->adjustment->adjust($item, $this->ben, 3);

    $item = $this->adjustment->withdraw($item->fresh(), $this->ben);

    expect($item->stakeholderIds()->all())->toBe([$this->anna->id])
        ->and($item->overhang())->toBe(3.0);
});

it('only changes shares of the lead\'s draft during the adjustment phase', function () {
    CartItem::factory()->for($this->round)->exact(7)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    $item = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'P'])->items()->firstOrFail();
    $this->round->update(['phase' => RoundPhase::Finalizing]);

    expect(fn () => $this->adjustment->adjust($item->fresh(), $this->ben, 3))
        ->toThrow(ValidationException::class, 'Die eigene Menge lässt sich nur in der Anpassungsphase ändern.');
});
