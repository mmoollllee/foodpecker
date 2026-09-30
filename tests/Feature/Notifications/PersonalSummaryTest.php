<?php

use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Models\CartItem;
use App\Models\Payment;
use App\Services\Notifications\PersonalSummary;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;

/**
 * Rule: every round mail tells each recipient what concerns only them —
 * their own amount and the votes still missing from them — without naming
 * anybody in front of the others.
 */
beforeEach(function () {
    ['group' => $this->group, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna, $this->ben]] = roundScenario(2, RoundPhase::Payment);
    $this->anna->update(['first_name' => 'Anna', 'last_name' => 'Acker']);
    $this->lead->update(['iban' => 'DE89370400440532013000', 'paypal_me' => 'lealead']);
});

it('tells each recipient their own amount and how to pay it', function () {
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->lead->id, 'amount_cents' => 2000]);
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->anna->id, 'amount_cents' => 4250]);
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->ben->id, 'amount_cents' => 3000, 'status' => PaymentStatus::Paid]);

    $due = PersonalSummary::of($this->round, NotificationKind::PaymentDue);
    $later = PersonalSummary::of($this->round, NotificationKind::OrderPlaced);

    expect($due->linesFor($this->anna))->toBe([
        'Dein Anteil: **42,50 €**',
        'Verwendungszweck: '.$this->round->title.' – Anna Acker',
        '[42,50 € mit PayPal zahlen](https://paypal.me/lealead/42.50EUR)',
    ])
        ->and($due->linesFor($this->ben))->toBe(['Dein Anteil: 30,00 € — schon bezahlt, danke!'])
        ->and($due->linesFor($this->lead))->toBe([])
        ->and($later->linesFor($this->anna))->toContain('Dein Anteil: **42,50 €**')
        ->and($later->linesFor($this->ben))->toBe([])
        ->and($due->openPaymentUserIds())->toBe([$this->anna->id]);
});

it('names what is still open after a partial payment', function () {
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->anna->id, 'amount_cents' => 4250, 'paid_cents' => 2000]);

    expect(PersonalSummary::of($this->round, NotificationKind::Custom)->linesFor($this->anna))
        ->toContain('Dein Anteil: **42,50 €** — eingegangen sind 20,00 €, offen sind noch **22,50 €**')
        ->toContain('[22,50 € mit PayPal zahlen](https://paypal.me/lealead/22.50EUR)');
});

it('tells everybody which votes are still missing from them', function () {
    $this->round->update(['phase' => RoundPhase::Negotiating]);
    $rice = productWithTier($this->group, packageAmount: 10, priceCents: 3000);
    $oats = productWithTier($this->group, packageAmount: 10, priceCents: 2000);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => $oats->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $oats->id]);
    $proposal = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'Vorschlag A']);
    app(ProposalWorkflow::class)->publish($proposal, $this->lead);
    $this->round->update(['phase' => RoundPhase::Finalizing]);

    foreach ($proposal->items as $item) {
        app(ProposalWorkflow::class)->vote($item, $this->ben, VoteValue::Up);
    }

    app(ProposalWorkflow::class)->vote($proposal->items->first(), $this->anna, VoteValue::Up);

    $summary = PersonalSummary::of($this->round->fresh(), NotificationKind::VoteReminder);

    expect($summary->linesFor($this->anna))->toBe(['Deine Stimme fehlt noch bei einer Position in „Vorschlag A“.'])
        ->and($summary->linesFor($this->ben))->toBe([])
        ->and($summary->pendingVoterIds())->toBe([$this->anna->id]);
});

it('promises money back in a cancelled round only to who paid', function () {
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->anna->id, 'amount_cents' => 1500, 'status' => PaymentStatus::Paid]);
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->ben->id, 'amount_cents' => 3000]);
    $this->round->update(['phase' => RoundPhase::Cancelled]);

    $summary = PersonalSummary::of($this->round, NotificationKind::RoundCancelled);

    expect($summary->linesFor($this->anna))->toBe(['Du hast schon 15,00 € bezahlt — das Geld bekommst du zurück.'])
        ->and($summary->linesFor($this->ben))->toBe([])
        ->and($summary->openPaymentUserIds())->toBe([]);
});

it('tells who gets money back for goods that did not arrive', function () {
    Payment::create(['round_id' => $this->round->id, 'user_id' => $this->anna->id, 'amount_cents' => 1500, 'status' => PaymentStatus::Paid, 'paid_cents' => 1500, 'refund_cents' => 300]);
    $this->round->update(['phase' => RoundPhase::Completed]);

    expect(PersonalSummary::of($this->round, NotificationKind::RoundCompleted)->linesFor($this->anna))
        ->toBe(['Du bekommst 3,00 € zurück — für Ware, die nicht ankam.']);
});
