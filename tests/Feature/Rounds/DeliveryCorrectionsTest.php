<?php

use App\Enums\PaymentStatus;
use App\Enums\ProductUnit;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Models\CartItem;
use App\Models\ProposalItem;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\DeliveryCorrections;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    ['group' => $this->group, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna, $this->ben]] = roundScenario(2, RoundPhase::Negotiating);
    $this->round->update(['lead_fee_percent' => 10, 'platform_fee_percent' => 0]);
    $this->corrections = app(DeliveryCorrections::class);
});

/**
 * Tomatoes in cartons of 6 jars, chosen as the final order and on their way.
 */
function orderedTomatoes(object $test, int $annaJars, int $benJars): ProposalItem
{
    $tomatoes = productWithTier($test->group, packageAmount: 6, priceCents: 1200, portion: 1);
    $tomatoes->update(['unit' => ProductUnit::Jar]);
    CartItem::factory()->for($test->round)->exact($annaJars)->create(['user_id' => $test->anna->id, 'product_id' => $tomatoes->id]);
    CartItem::factory()->for($test->round)->exact($benJars)->create(['user_id' => $test->ben->id, 'product_id' => $tomatoes->id]);

    $workflow = app(ProposalWorkflow::class);
    $proposal = app(ProposalBuilder::class)->createFromCarts($test->round, $test->lead, ['title' => 'P']);
    $workflow->publish($proposal, $test->lead);
    $test->round->update(['phase' => RoundPhase::Finalizing]);
    $item = $proposal->items()->sole();
    $workflow->vote($item, $test->anna, VoteValue::Up);
    $workflow->vote($item, $test->ben, VoteValue::Up);
    $workflow->choose($proposal->fresh(), $test->lead);
    $test->round->update(['phase' => RoundPhase::Delivery]);

    return $item->fresh();
}

it('takes missing goods from what was left over first, then from everybody in proportion', function () {
    $item = orderedTomatoes($this, annaJars: 8, benJars: 3);

    $item = $this->corrections->record($this->round->fresh(), $item, 6, 'Ein Karton fehlt', $this->lead);

    expect($item->allocations->firstWhere('user_id', $this->anna->id)->deliveredQuantity())->toBe(4.0)
        ->and($item->allocations->firstWhere('user_id', $this->ben->id)->deliveredQuantity())->toBe(2.0)
        ->and($item->delivery_note)->toBe('Ein Karton fehlt');
});

it('pays back the missing goods with the fees on them', function () {
    $item = orderedTomatoes($this, annaJars: 6, benJars: 6);

    $this->corrections->record($this->round->fresh(), $item, 6, null, $this->lead);

    expect($this->corrections->refundsFor($this->round->fresh()))->toBe([$this->anna->id => 660, $this->ben->id => 660])
        ->and($this->round->payments()->where('user_id', $this->anna->id)->value('refund_cents'))->toBe(660);
});

it('lets the lead decide who does without, but not hand out more than arrived', function () {
    $item = orderedTomatoes($this, annaJars: 6, benJars: 6);
    $item = $this->corrections->record($this->round->fresh(), $item, 6, null, $this->lead);

    expect(fn () => $this->corrections->setDeliveredFor($this->round->fresh(), $item, $this->ben->id, 6, $this->lead))
        ->toThrow(ValidationException::class, 'Es kamen nur 6 Glas an — so würde mehr ausgegeben.');

    $item = $this->corrections->setDeliveredFor($this->round->fresh(), $item, $this->anna->id, 0, $this->lead);
    $this->corrections->setDeliveredFor($this->round->fresh(), $item, $this->ben->id, 6, $this->lead);

    expect($this->corrections->refundsFor($this->round->fresh()))->toBe([$this->anna->id => 1320]);
});

it('owes a refund to whoever paid already, until the lead pays it back', function () {
    $item = orderedTomatoes($this, annaJars: 6, benJars: 6);
    $this->round->payments()->update(['status' => PaymentStatus::Paid]);
    $this->corrections->record($this->round->fresh(), $item, 6, null, $this->lead);
    $payment = $this->round->payments()->where('user_id', $this->anna->id)->sole();

    expect($payment->refundOwedCents())->toBe(660)
        ->and($payment->outstandingCents())->toBe(0);

    $this->corrections->markRefunded($payment, $this->lead);

    expect($payment->fresh()->refundOwedCents())->toBe(0);
});

it('lets somebody who has not paid yet simply pay less', function () {
    $item = orderedTomatoes($this, annaJars: 6, benJars: 6);

    $this->corrections->record($this->round->fresh(), $item, 6, null, $this->lead);
    $payment = $this->round->payments()->where('user_id', $this->anna->id)->sole();

    expect($payment->totalCents())->toBe(1320)
        ->and($payment->outstandingCents())->toBe(660)
        ->and($payment->refundOwedCents())->toBe(0);
});

it('records differences only once the order is out', function () {
    $item = orderedTomatoes($this, annaJars: 6, benJars: 6);
    $this->round->update(['phase' => RoundPhase::Payment]);

    expect(fn () => $this->corrections->record($this->round->fresh(), $item, 6, null, $this->lead))
        ->toThrow(ValidationException::class, 'Lieferdifferenzen werden eingetragen, sobald bestellt ist.');
});
