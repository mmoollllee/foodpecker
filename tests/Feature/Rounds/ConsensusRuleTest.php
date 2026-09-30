<?php

use App\Enums\PaymentStatus;
use App\Enums\ProposalStatus;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Models\CartItem;
use App\Models\OrderProposal;
use App\Models\Payment;
use App\Models\Pickup;
use App\Models\User;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\ConsensusChecker;
use App\Services\Rounds\PhaseTransitioner;
use App\Services\Rounds\SupplierFeedback;
use Illuminate\Validation\ValidationException;

/**
 * Rule: only people who receive a share of an item decide about it, and a
 * proposal can only become the final order when every one of them agreed.
 */
beforeEach(function () {
    ['group' => $this->group, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna, $this->ben, $this->cleo]] = roundScenario(3, RoundPhase::Negotiating);

    $this->rice = productWithTier($this->group, packageAmount: 10, priceCents: 3000);
    $this->mustard = productWithTier($this->group, packageAmount: 1, priceCents: 400, portion: 1);

    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => $this->rice->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $this->rice->id]);
    CartItem::factory()->for($this->round)->exact(2)->create(['user_id' => $this->cleo->id, 'product_id' => $this->mustard->id]);

    $this->proposal = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'Vorschlag']);
    $this->workflow = app(ProposalWorkflow::class);
    $this->workflow->publish($this->proposal, $this->lead);
    $this->round->update(['phase' => RoundPhase::Finalizing]);

    $this->riceItem = $this->proposal->items()->where('product_id', $this->rice->id)->firstOrFail();
    $this->mustardItem = $this->proposal->items()->where('product_id', $this->mustard->id)->firstOrFail();
});

function approveAll(OrderProposal $proposal, ProposalWorkflow $workflow): void
{
    foreach ($proposal->items()->with('allocations.user')->get() as $item) {
        foreach ($item->allocations as $allocation) {
            $workflow->vote($item, $allocation->user, VoteValue::Up);
        }
    }
}

it('counts only the votes of the people who receive a share of an item', function () {
    // Cleo gets no rice: her thumbs down on the rice is only an opinion.
    $this->workflow->vote($this->riceItem, $this->cleo, VoteValue::Down, 'Zu viel Reis für die Gruppe');

    approveAll($this->proposal, $this->workflow);

    $consensus = app(ConsensusChecker::class)->evaluate($this->proposal->fresh());

    expect($consensus->forItem($this->riceItem->id)->stakeholderIds)->toEqualCanonicalizing([$this->anna->id, $this->ben->id])
        ->and($consensus->forItem($this->mustardItem->id)->stakeholderIds)->toBe([$this->cleo->id])
        ->and($consensus->isUnanimous())->toBeTrue();
});

it('lets people who ordered a product decide on it even when the proposal gives them nothing', function () {
    $builder = app(ProposalBuilder::class);
    $version = $builder->createNewVersion($this->proposal, $this->lead);
    $builder->setAllocation($version->items()->where('product_id', $this->rice->id)->firstOrFail(), $this->ben->id, 0);
    $this->workflow->publish($version->fresh(), $this->lead);

    $riceItem = $version->items()->where('product_id', $this->rice->id)->firstOrFail();
    $this->workflow->vote($riceItem, $this->anna, VoteValue::Up);
    $this->workflow->vote($version->items()->where('product_id', $this->mustard->id)->firstOrFail(), $this->cleo, VoteValue::Up);

    expect(app(ConsensusChecker::class)->evaluate($version->fresh())->pendingUserIds())->toBe([$this->ben->id]);

    $this->workflow->vote($riceItem, $this->ben, VoteValue::Down, 'Ich wollte doch Reis');

    expect(app(ConsensusChecker::class)->evaluate($version->fresh())->rejections())
        ->toBe([$this->ben->id => [$riceItem->id => 'Ich wollte doch Reis']]);
});

it('blocks the proposal while a stakeholder has not voted or voted thumbs down', function () {
    $this->workflow->vote($this->riceItem, $this->anna, VoteValue::Up);
    $this->workflow->vote($this->mustardItem, $this->cleo, VoteValue::Up);

    $consensus = app(ConsensusChecker::class)->evaluate($this->proposal->fresh());
    expect($consensus->isUnanimous())->toBeFalse()
        ->and($consensus->pendingUserIds())->toBe([$this->ben->id]);

    $this->workflow->vote($this->riceItem, $this->ben, VoteValue::Down, 'Lieber nur 3 kg');

    $consensus = app(ConsensusChecker::class)->evaluate($this->proposal->fresh());
    expect($consensus->isUnanimous())->toBeFalse()
        ->and($consensus->rejections())->toBe([$this->ben->id => [$this->riceItem->id => 'Lieber nur 3 kg']]);

    expect(fn () => $this->workflow->choose($this->proposal->fresh(), $this->lead))
        ->toThrow(ValidationException::class, 'Noch nicht einstimmig');
});

it('requires a reason for a thumbs down', function () {
    expect(fn () => $this->workflow->vote($this->riceItem, $this->anna, VoteValue::Down))
        ->toThrow(ValidationException::class, 'Bitte begründe dein Daumen runter.');

    expect(fn () => $this->workflow->vote($this->riceItem, $this->anna, VoteValue::Down, '  '))
        ->toThrow(ValidationException::class);

    $vote = $this->workflow->vote($this->riceItem, $this->anna, VoteValue::Down, 'Zu teuer');

    expect($vote->reason)->toBe('Zu teuer');
});

it('only lets active participants of the round vote', function () {
    $outsider = User::factory()->create();
    $this->group->members()->attach($outsider->id, ['role' => 'participant']);

    expect(fn () => $this->workflow->vote($this->riceItem, $outsider, VoteValue::Up))
        ->toThrow(ValidationException::class, 'Nur Teilnehmer der Runde können abstimmen.');

    $this->round->participants()->where('user_id', $this->cleo->id)->update(['removed' => true]);

    expect(fn () => $this->workflow->vote($this->mustardItem, $this->cleo->fresh(), VoteValue::Up))
        ->toThrow(ValidationException::class, 'Du wurdest aus dieser Runde ausgeschlossen.');
});

it('only accepts votes on published proposals', function () {
    $this->workflow->withdraw($this->proposal, $this->lead);

    expect(fn () => $this->workflow->vote($this->riceItem->fresh(), $this->anna, VoteValue::Up))
        ->toThrow(ValidationException::class, 'Abstimmen ist nur bei freigegebenen Vorschlägen möglich.');
});

it('chooses a unanimous proposal and creates payments and pickups for everybody in it', function () {
    approveAll($this->proposal, $this->workflow);

    $this->workflow->choose($this->proposal->fresh(), $this->lead);

    expect($this->proposal->fresh()->status)->toBe(ProposalStatus::Chosen)
        ->and($this->round->fresh()->chosen_proposal_id)->toBe($this->proposal->id);

    $payments = Payment::where('round_id', $this->round->id)->get();

    expect($payments->pluck('user_id')->all())->toEqualCanonicalizing([$this->anna->id, $this->ben->id, $this->cleo->id])
        ->and($payments->every(fn (Payment $payment) => $payment->status === PaymentStatus::Pending))->toBeTrue()
        ->and(Pickup::where('round_id', $this->round->id)->count())->toBe(3);
});

it('only chooses the final order during the confirmation phase', function () {
    approveAll($this->proposal, $this->workflow);
    $this->round->update(['phase' => RoundPhase::Negotiating]);

    expect(fn () => $this->workflow->choose($this->proposal->fresh(), $this->lead))
        ->toThrow(ValidationException::class, 'Die finale Bestellung wird in der Bestätigungsphase gewählt.');
});

it('does not let the round enter the payment phase without a unanimous choice', function () {
    $transitioner = app(PhaseTransitioner::class);

    expect($transitioner->missingRequirements($this->round, RoundPhase::Payment))
        ->toContain('Bitte zuerst einen einstimmig bestätigten Vorschlag als finale Bestellung wählen.');

    approveAll($this->proposal, $this->workflow);
    $this->workflow->choose($this->proposal->fresh(), $this->lead);

    $transitioner->transition($this->round->fresh(), RoundPhase::Payment, $this->lead);

    expect($this->round->fresh()->phase)->toBe(RoundPhase::Payment);
});

it('counts an approval for a new version that gives the person the same share', function () {
    approveAll($this->proposal, $this->workflow);
    $builder = app(ProposalBuilder::class);
    $version = $builder->createNewVersion($this->proposal, $this->lead);
    $builder->setAllocation($version->items()->where('product_id', $this->mustard->id)->firstOrFail(), $this->cleo->id, 3);
    $this->workflow->publish($version->fresh(), $this->lead);

    $consensus = app(ConsensusChecker::class)->evaluate($version->fresh());
    $riceItem = $version->items()->where('product_id', $this->rice->id)->firstOrFail();

    expect($consensus->pendingUserIds())->toBe([$this->cleo->id])
        ->and($consensus->forItem($riceItem->id)->carriedOverFrom)->toBe([$this->anna->id => $this->proposal->id, $this->ben->id => $this->proposal->id]);
});

it('asks again when the same share got more expensive', function () {
    approveAll($this->proposal, $this->workflow);
    $this->round->update(['phase' => RoundPhase::Negotiating]);
    app(SupplierFeedback::class)->record($this->round, $this->rice->supplier, ['prices' => [$this->rice->priceTiers->first()->id => 3500]], $this->lead);
    $version = app(ProposalBuilder::class)->createNewVersion($this->proposal, $this->lead);
    $this->workflow->publish($version->fresh(), $this->lead);

    $consensus = app(ConsensusChecker::class)->evaluate($version->fresh());

    expect($consensus->pendingUserIds())->toEqualCanonicalizing([$this->anna->id, $this->ben->id]);
});

it('keeps an approval when the same share costs at most 2 % more', function () {
    approveAll($this->proposal, $this->workflow);
    $this->round->update(['phase' => RoundPhase::Negotiating]);
    $sack = $this->rice->priceTiers->first()->id;
    $pendingWithSackAt = function (int $priceCents) use ($sack): array {
        app(SupplierFeedback::class)->record($this->round, $this->rice->supplier, ['prices' => [$sack => $priceCents]], $this->lead);
        $version = app(ProposalBuilder::class)->createNewVersion($this->proposal, $this->lead);
        $this->workflow->publish($version->fresh(), $this->lead);

        return app(ConsensusChecker::class)->evaluate($version->fresh())->pendingUserIds();
    };

    // Each 5 kg share was 15,00 €: 15,30 € is exactly 2 % more, 15,31 € a cent beyond.
    expect($pendingWithSackAt(3060))->toBe([])
        ->and($pendingWithSackAt(3062))->toEqualCanonicalizing([$this->anna->id, $this->ben->id]);
});

it('lets the latest vote on the same share count in every proposal', function () {
    approveAll($this->proposal, $this->workflow);
    $counter = app(ProposalBuilder::class)->createNewVersion($this->proposal, $this->ben);
    $this->workflow->publish($counter->fresh(), $this->ben);
    $this->travel(1)->minutes();
    $this->workflow->vote($counter->items()->where('product_id', $this->rice->id)->firstOrFail(), $this->anna, VoteValue::Down, 'Doch lieber weniger Reis');
    $third = app(ProposalBuilder::class)->createNewVersion($this->proposal, $this->lead);
    $this->workflow->publish($third->fresh(), $this->lead);

    $consensus = app(ConsensusChecker::class)->evaluate($third->fresh());

    expect($consensus->rejections())->toBe([$this->anna->id => [$third->items()->where('product_id', $this->rice->id)->value('id') => 'Doch lieber weniger Reis']]);
});

it('carries an approval over to a proposal that was published before', function () {
    $counter = app(ProposalBuilder::class)->createNewVersion($this->proposal, $this->ben);
    $this->workflow->publish($counter->fresh(), $this->ben);
    approveAll($counter->fresh(), $this->workflow);

    expect(app(ConsensusChecker::class)->evaluate($this->proposal->fresh())->isUnanimous())->toBeTrue();
});

it('asks again when a share that came in whole packages is weighed out now', function () {
    CartItem::factory()->for($this->round)->exact(10)->create([
        'user_id' => $this->cleo->id, 'product_id' => $this->rice->id, 'whole_packages' => true,
    ]);
    $builder = app(ProposalBuilder::class);
    $whole = $builder->createFromCarts($this->round, $this->lead, ['title' => 'Mit ganzem Sack']);
    $this->workflow->publish($whole->fresh(), $this->lead);
    approveAll($whole->fresh(), $this->workflow);

    $version = $builder->createNewVersion($whole->fresh(), $this->lead);
    $riceItem = $builder->setAllocation($version->items()->where('product_id', $this->rice->id)->firstOrFail(), $this->cleo->id, 10);
    $this->workflow->publish($version->fresh(), $this->lead);
    $cleo = $riceItem->allocations->firstWhere('user_id', $this->cleo->id);

    expect([(float) $cleo->quantity, $cleo->share_cents, $cleo->package_counts])->toBe([10.0, 3000, null])
        ->and(app(ConsensusChecker::class)->evaluate($version->fresh())->pendingUserIds())->toBe([$this->cleo->id]);
});
