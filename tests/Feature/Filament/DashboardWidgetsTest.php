<?php

use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Filament\Widgets\CurrentRound;
use App\Filament\Widgets\GroupStatsOverview;
use App\Filament\Widgets\MyTasks;
use App\Models\CartItem;
use App\Models\PickupDate;
use App\Models\Round;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\ParticipantExclusion;
use App\Services\Rounds\SupplierOrders;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    ['group' => $this->group, 'round' => $this->round, 'lead' => $this->lead, 'members' => [$this->anna, $this->ben]] = roundScenario(2, RoundPhase::Negotiating);

    $rice = productWithTier($this->group, packageAmount: 10, priceCents: 3000);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->for($this->round)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $rice->id]);

    $this->proposal = app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'Vorschlag A']);
    app(ProposalWorkflow::class)->publish($this->proposal, $this->lead);
    $this->round->update(['phase' => RoundPhase::Finalizing]);
});

it('counts every member once', function () {
    actingInGroup($this->lead, $this->group);

    Livewire::test(GroupStatsOverview::class)->assertSeeInOrder(['Mitglieder', '3']);
});

it('asks the people involved to vote', function () {
    actingInGroup($this->anna, $this->group);

    $titles = collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title');

    expect($titles)->toContain('1 offene Abstimmung(en) in „Vorschlag A“');
});

it('tells the lead when a proposal is blocked or ready', function () {
    $item = $this->proposal->items()->firstOrFail();
    app(ProposalWorkflow::class)->vote($item, $this->anna, VoteValue::Down, 'Zu viel');

    actingInGroup($this->lead, $this->group);
    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->toContain('„Vorschlag A“ wird blockiert');

    app(ProposalWorkflow::class)->vote($item, $this->anna, VoteValue::Up);
    app(ProposalWorkflow::class)->vote($item, $this->ben, VoteValue::Up);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->toContain('„Vorschlag A“ ist einstimmig');
});

it('gives excluded participants no tasks in the round', function () {
    app(ParticipantExclusion::class)->exclude($this->round, $this->ben, 'Blockiert', $this->lead);

    actingInGroup($this->ben, $this->group);

    expect(Livewire::test(MyTasks::class)->viewData('tasks'))->toBe([]);
});

it('shows the personal tasks first, then the running round, then the group figures', function () {
    actingInGroup($this->lead, $this->group);

    expect(array_values(Filament::getWidgets()))->toBe([MyTasks::class, CurrentRound::class, GroupStatsOverview::class]);
});

it('shows the running round and where you stand in it', function () {
    actingInGroup($this->anna, $this->group);

    Livewire::test(CurrentRound::class)
        ->assertSee($this->round->title)
        ->assertSee('Bestätigung')
        ->assertSee('Du bist dabei — 1 Artikel im Warenkorb.')
        ->assertSeeHtml('?phase=payment');
});

it('points to the last round and to the next one while no round is running', function () {
    $this->round->update(['phase' => RoundPhase::Completed]);

    actingInGroup($this->lead, $this->group);

    Livewire::test(CurrentRound::class)
        ->assertSee('Gerade läuft keine Bestellrunde.')
        ->assertSee($this->round->title)
        ->assertSee('Neue Runde starten');

    actingInGroup($this->anna, $this->group);

    Livewire::test(CurrentRound::class)
        ->assertSee('Gerade läuft keine Bestellrunde.')
        ->assertDontSee('Neue Runde starten');
});

it('lets a prepared draft wait until the running round is over', function () {
    Round::factory()->for($this->group)->draft()->create(['lead_user_id' => $this->lead->id, 'title' => 'Nächste Runde']);

    actingInGroup($this->lead, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->toContain('Entwurf „Nächste Runde“ ist vorbereitet');

    $this->round->update(['phase' => RoundPhase::Completed]);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->toContain('Entwurf „Nächste Runde“ starten');
});

it('reminds the lead to set pickup dates once the order is out', function () {
    $this->round->update(['phase' => RoundPhase::Delivery]);

    actingInGroup($this->lead, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->toContain('Abholtermine für „'.$this->round->title.'“ festlegen');

    PickupDate::create(['round_id' => $this->round->id, 'scheduled_at' => now()->addWeek()]);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('title'))
        ->not->toContain('Abholtermine für „'.$this->round->title.'“ festlegen');
});

it('tells the lead which suppliers still owe an answer', function () {
    $this->round->update(['phase' => RoundPhase::Negotiating]);
    $supplier = $this->round->cartItems()->firstOrFail()->product->supplier;

    actingInGroup($this->lead, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('description'))
        ->toContain('Noch ohne Rückmeldung: '.$supplier->name.'. Danach den Vorschlag prüfen und zur Abstimmung stellen.');
});

it('tells the lead where the order still has to go out and what still has to arrive', function () {
    $supplier = $this->round->cartItems()->firstOrFail()->product->supplier;
    $this->round->update(['chosen_proposal_id' => $this->proposal->id, 'phase' => RoundPhase::Ordering]);

    actingInGroup($this->lead, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('description'))
        ->toContain('Noch zu bestellen: '.$supplier->name.'.');

    app(SupplierOrders::class)->markOrdered($this->round, $supplier, $this->lead);
    $this->round->update(['phase' => RoundPhase::Delivery]);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->pluck('description'))
        ->toContain('Noch nicht angekommen: '.$supplier->name.'.');
});

it('invites participants to top up packages of the lead\'s draft that don\'t add up', function () {
    $rest = productWithTier($this->group, packageAmount: 25, priceCents: 5000);
    $rest->update(['name' => 'Rübenzucker']);
    $this->round->update(['phase' => RoundPhase::Negotiating]);
    CartItem::factory()->for($this->round)->exact(17)->create(['user_id' => $this->anna->id, 'product_id' => $rest->id]);
    app(ProposalBuilder::class)->createFromCarts($this->round, $this->lead, ['title' => 'Vorschlag B']);

    actingInGroup($this->ben, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->firstWhere('title', 'Gebinde in „'.$this->round->title.'“ auffüllen?')['description'])
        ->toContain('Rübenzucker (8 kg übrig)');
});

it('keeps reminding of open payments after the order went out', function () {
    $this->round->update(['phase' => RoundPhase::Delivery]);
    $this->round->payments()->create(['user_id' => $this->anna->id, 'amount_cents' => 1650, 'paid_cents' => 1000]);

    actingInGroup($this->anna, $this->group);

    expect(collect(Livewire::test(MyTasks::class)->viewData('tasks'))->firstWhere('title', 'Anteil für „'.$this->round->title.'“ überweisen')['description'])
        ->toStartWith('6,50 €');
});

it('tells whoever starts rounds when several people have something in their carts for the next round', function () {
    $this->round->update(['phase' => RoundPhase::Completed]);
    $rice = productWithTier($this->group, packageAmount: 10, priceCents: 3000);
    CartItem::factory()->forNextRound($this->group)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->forNextRound($this->group)->exact(5)->create(['user_id' => $this->ben->id, 'product_id' => $rice->id]);

    actingInGroup($this->lead, $this->group);
    Livewire::test(MyTasks::class)->assertSee('Für die nächste Runde: 2 Personen, ≈ 30,00 €');

    actingInGroup($this->anna, $this->group);
    Livewire::test(MyTasks::class)->assertDontSee('Für die nächste Runde: 2 Personen');
});

it('waits for the wishes of more than one person before it suggests a round', function () {
    $this->round->update(['phase' => RoundPhase::Completed]);
    CartItem::factory()->forNextRound($this->group)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => productWithTier($this->group)->id]);
    actingInGroup($this->lead, $this->group);

    Livewire::test(MyTasks::class)->assertDontSee('Für die nächste Runde:');
});

it('asks to check what the round took over from the own cart', function () {
    $this->round->update(['phase' => RoundPhase::Shopping]);
    CartItem::where('round_id', $this->round->id)->where('user_id', $this->anna->id)->update(['carried_over_at' => now()]);
    actingInGroup($this->anna, $this->group);

    Livewire::test(MyTasks::class)
        ->assertSee(['Warenkorb für „'.$this->round->title.'“ prüfen', '1 Artikel aus deinem Warenkorb ist jetzt in dieser Runde — passt noch alles?']);
});

it('shows what the carts hold for the next round while no round is running', function () {
    $this->round->update(['phase' => RoundPhase::Completed]);
    CartItem::factory()->forNextRound($this->group)->exact(5)->create(['user_id' => $this->anna->id, 'product_id' => productWithTier($this->group, packageAmount: 10, priceCents: 3000)->id]);
    actingInGroup($this->ben, $this->group);

    Livewire::test(CurrentRound::class)
        ->assertSee(['In den Warenkörben für die nächste Runde:', '1 Person · 1 Artikel · ≈ 30,00 €', 'Zum Warenkorb']);
});
