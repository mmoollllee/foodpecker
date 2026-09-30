<?php

use App\Enums\GroupRole;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Models\Activity;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Round;
use App\Models\RoundParticipant;
use App\Models\User;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\NextRoundItems;
use App\Services\Rounds\PhaseTransitioner;

/**
 * A group whose owner prepared a round, and members who don't take part in
 * it yet.
 *
 * @return array{group: Group, round: Round, lead: User, members: array<int, User>}
 */
function groupWithDraftRound(int $members = 2): array
{
    $lead = User::factory()->create();
    $group = Group::factory()->create(['owner_id' => $lead->id]);
    $round = Round::factory()->for($group)->draft()->create(['lead_user_id' => $lead->id]);
    RoundParticipant::create(['round_id' => $round->id, 'user_id' => $lead->id]);

    $people = User::factory()->count($members)->create()->each(
        fn (User $user) => $group->members()->attach($user->id, ['role' => GroupRole::Participant->value, 'joined_at' => now()]),
    );

    return ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => $people->all()];
}

it('takes over what the carts hold for the next round when the round starts', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna, $ben]] = groupWithDraftRound();
    $rice = productWithTier($group);
    CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id, 'created_at' => '2026-06-01 09:00:00']);
    CartItem::factory()->forNextRound($group)->flexible(2, 4)->create(['user_id' => $ben->id, 'product_id' => $rice->id, 'notes' => 'gern mehr']);

    app(PhaseTransitioner::class)->transition($round, RoundPhase::Shopping, $lead);

    $carts = $round->cartItems()->get()->keyBy('user_id');

    expect($group->nextRoundItems()->count())->toBe(0)
        ->and($carts->get($anna->id)->summary())->toBe('5 kg')
        ->and($carts->get($anna->id)->created_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
        ->and($carts->get($anna->id)->isCarriedOver())->toBeTrue()
        ->and($carts->get($ben->id)->summary())->toBe('2–4 kg')
        ->and($carts->get($ben->id)->notes)->toBe('gern mehr')
        ->and($round->participants()->pluck('user_id')->all())->toContain($anna->id, $ben->id)
        ->and(Activity::query()->where('action', 'cart_items_carried_over')->sole()->describe())->toContain('2 Artikel aus den Warenkörben für die nächste Runde übernommen');
});

it('leaves for the next round what the round does not sell and what no longer fits', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna, $ben]] = groupWithDraftRound();
    $rice = productWithTier($group, portion: 1);
    $oil = productWithTier($group);
    $round->availableProducts()->attach($rice->id);
    // Put into the cart in half kilograms before the rice went out in whole ones.
    $halves = CartItem::factory()->forNextRound($group)->exact(1.5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    $notSold = CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => $oil->id]);
    CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $ben->id, 'product_id' => $rice->id]);

    app(PhaseTransitioner::class)->transition($round, RoundPhase::Shopping, $lead);

    expect($group->nextRoundItems()->pluck('id')->sort()->values()->all())->toBe([$halves->id, $notSold->id])
        ->and($round->cartItems()->pluck('user_id')->all())->toBe([$ben->id]);
});

it('lets whoever put it into the cart first into a round with a participant limit', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna, $ben]] = groupWithDraftRound();
    $round->update(['max_participants' => 2]);
    $rice = productWithTier($group);
    $oil = productWithTier($group);
    // Saved first, but put into the cart a day after Ben's rice.
    $annasRice = CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id, 'created_at' => '2026-06-02 12:00:00']);
    CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $ben->id, 'product_id' => $rice->id, 'created_at' => '2026-06-01 12:00:00']);
    CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $ben->id, 'product_id' => $oil->id, 'created_at' => '2026-06-03 12:00:00']);

    app(PhaseTransitioner::class)->transition($round, RoundPhase::Shopping, $lead);

    expect($round->cartItems()->where('user_id', $ben->id)->count())->toBe(2)
        ->and($group->nextRoundItems()->pluck('id')->all())->toBe([$annasRice->id]);
});

it('takes over again when the lead goes back to shopping', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $rice = productWithTier($group);
    $salt = productWithTier($group);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    // Went into the cart while the round was negotiating.
    CartItem::factory()->forNextRound($group)->exact(1)->create(['user_id' => $anna->id, 'product_id' => $salt->id]);

    app(PhaseTransitioner::class)->transition($round, RoundPhase::Shopping, $lead);

    expect($round->cartItems()->where('product_id', $rice->id)->sole()->summary())->toBe('5 kg')
        ->and($round->cartItems()->where('product_id', $salt->id)->sole()->isCarriedOver())->toBeTrue()
        ->and($group->nextRoundItems()->exists())->toBeFalse();
});

it('puts the wishes of a cancelled round back into the carts, from the date they were made', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna, $ben, $cleo]] = roundScenario(3, RoundPhase::Shopping);
    $rice = productWithTier($group);
    $oil = productWithTier($group);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $oil->id, 'created_at' => '2026-06-01 09:00:00']);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($round)->flexible(1, 2)->create(['user_id' => $ben->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($round)->exact(3)->create(['user_id' => $cleo->id, 'product_id' => $rice->id]);
    RoundParticipant::where(['round_id' => $round->id, 'user_id' => $cleo->id])->update(['removed' => true]);
    // Anna put rice into her cart for the next round in the meantime.
    CartItem::factory()->forNextRound($group)->exact(3)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    app(PhaseTransitioner::class)->transition($round, RoundPhase::Cancelled, $lead, 'Mühle liefert nicht');

    $waiting = $group->nextRoundItems()->get()->map(fn (CartItem $item): array => [$item->user_id, $item->product_id, $item->summary(), $item->returned_from_round_id]);

    expect($waiting->all())->toEqualCanonicalizing([
        [$anna->id, $oil->id, '5 kg', $round->id],
        [$anna->id, $rice->id, '3 kg', null],
        [$ben->id, $rice->id, '1–2 kg', $round->id],
    ])
        ->and($group->nextRoundItems()->where('product_id', $oil->id)->sole()->created_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
        ->and($round->cartItems()->count())->toBe(4);
});

it('puts back into the cart what the final order does not give somebody', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna, $ben]] = roundScenario(2, RoundPhase::Negotiating);
    $rice = productWithTier($group, packageAmount: 10);
    $lentils = productWithTier($group, packageAmount: 25);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($round)->exact(5)->create(['user_id' => $ben->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($round)->exact(3)->create(['user_id' => $anna->id, 'product_id' => $lentils->id]);
    $builder = app(ProposalBuilder::class);
    $proposal = $builder->createFromCarts($round, $lead, ['title' => 'Vorschlag']);
    $builder->setDropped($proposal->items()->where('product_id', $lentils->id)->sole(), true);
    $workflow = app(ProposalWorkflow::class);
    $workflow->publish($proposal->fresh(), $lead);
    $round->update(['phase' => RoundPhase::Finalizing]);
    foreach ($proposal->items()->get() as $item) {
        $workflow->vote($item, $anna, VoteValue::Up);
        $workflow->vote($item, $ben, VoteValue::Up);
    }
    $workflow->choose($proposal->fresh(), $lead);

    app(PhaseTransitioner::class)->transition($round->fresh(), RoundPhase::Payment, $lead);

    expect($group->nextRoundItems()->get()->map(fn (CartItem $item): array => [$item->user_id, $item->product_id, $item->summary()])->all())
        ->toBe([[$anna->id, $lentils->id, '3 kg']]);
});

it('tells why a wish waits for the next round while the round is shopping', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Shopping);
    $flour = productWithTier($group, portion: 1);
    $beans = productWithTier($group, portion: 1);
    $oil = productWithTier($group);
    $gone = productWithTier($group);
    $round->availableProducts()->attach([$flour->id, $beans->id, $gone->id]);
    $waiting = collect([$flour, $oil, $gone])->mapWithKeys(fn ($product): array => [
        $product->id => CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => $product->id]),
    ]);
    $halfBeans = CartItem::factory()->forNextRound($group)->exact(1.5)->create(['user_id' => $anna->id, 'product_id' => $beans->id]);
    $gone->delete();

    $reasons = app(NextRoundItems::class)->reasonsFor($round, $anna, $group->nextRoundItems()->orderBy('id')->get());

    expect($reasons->all())->toBe([
        $waiting[$flour->id]->id => 'Passt jetzt in diese Runde — „Ändern“ und speichern legt es hinein.',
        $waiting[$oil->id]->id => 'Nicht im Sortiment dieser Runde.',
        $waiting[$gone->id]->id => 'Gibt es nicht mehr im Sortiment der Gruppe.',
        $halfBeans->id => $beans->name.' wird in Portionen zu 1 kg verteilt — bitte ein Vielfaches davon angeben.',
    ]);
});

it('previews how many wishes a round takes over and how many keep waiting', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna, $ben]] = groupWithDraftRound();
    $rice = productWithTier($group);
    $oil = productWithTier($group);
    $round->availableProducts()->attach($rice->id);
    CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => $oil->id]);
    CartItem::factory()->forNextRound($group)->exact(5)->create(['user_id' => $ben->id, 'product_id' => $rice->id]);

    expect(app(NextRoundItems::class)->preview($round))->toBe(['items' => 2, 'people' => 2, 'staying' => 1]);
});
