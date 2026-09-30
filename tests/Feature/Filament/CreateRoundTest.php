<?php

use App\Enums\RoundPhase;
use App\Filament\Resources\Rounds\Pages\CreateRound;
use App\Models\CartItem;
use App\Models\Round;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Wizard;
use Livewire\Livewire;

beforeEach(function () {
    ['group' => $this->group, 'lead' => $this->lead] = roundScenario(1, RoundPhase::Completed);

    actingInGroup($this->lead, $this->group);
});

it('asks for the finances in the first step of the wizard', function () {
    $form = Livewire::test(CreateRound::class)->instance()->getSchema('form');
    $wizard = $form->getComponent(fn ($component): bool => $component instanceof Wizard);
    $firstStep = array_values($wizard->getChildSchema()->getComponents())[0];

    expect($firstStep->getLabel())->toBe('Eckdaten')
        ->and(array_keys($firstStep->getChildSchema()->getFlatFields(withHidden: true)))
        ->toContain('title', 'lead_fee_percent', 'platform_fee_percent');
});

it('saves the finances set in the wizard', function () {
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRound::class)
        ->fillForm([
            'title' => 'Herbst',
            'lead_fee_percent' => 80,
            'platform_fee_percent' => 1.5,
            'pickup_location' => 'Bei mir',
        ])
        ->call('create')
        ->assertHasFormErrors(['lead_fee_percent' => 'max'])
        ->fillForm(['lead_fee_percent' => 3])
        ->call('create')
        ->assertHasNoFormErrors();

    $round = Round::where('title', 'Herbst')->firstOrFail();

    expect((float) $round->lead_fee_percent)->toBe(3.0)
        ->and((float) $round->platform_fee_percent)->toBe(1.5)
        ->and($round->shopping_deadline->toDateString())->toBe(now()->addDays(14)->toDateString());

    $undoRepeaterFake();
});

it('fits into four steps, so the wizard header shows all of them', function () {
    Livewire::test(CreateRound::class)
        ->assertWizardStepExists(4)
        ->assertSee('Eckdaten')
        ->assertSee('Finanzen')
        ->assertSee('Aufwandsentschädigung für den Lead');
});

it('saves the deadlines picked as single dates', function () {
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRound::class)
        ->fillForm([
            'title' => 'Winter',
            'lead_fee_percent' => 2,
            'platform_fee_percent' => 1,
            'pickup_location' => 'Bei mir',
            'shopping_deadline' => '2026-11-02',
            'negotiation_deadline' => '2026-11-01',
        ])
        ->call('create')
        ->assertHasFormErrors(['negotiation_deadline' => 'after_or_equal'])
        ->fillForm([
            'negotiation_deadline' => '2026-11-09',
            'finalization_deadline' => '2026-11-16',
            'payment_deadline' => '2026-11-23',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $round = Round::where('title', 'Winter')->firstOrFail();

    expect($round->shopping_deadline->toDateString())->toBe('2026-11-02')
        ->and($round->negotiation_deadline->toDateString())->toBe('2026-11-09');

    $undoRepeaterFake();
});

it('takes a deadline on the same day as the suggested one before it', function () {
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRound::class)
        ->fillForm([
            'title' => 'Frühling',
            'lead_fee_percent' => 2,
            'platform_fee_percent' => 1,
            'pickup_location' => 'Bei mir',
            'negotiation_deadline' => now()->addDays(14)->toDateString(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();
});

it('preselects what the carts hold for the next round when the round is started from them', function () {
    $rice = productWithTier($this->group);
    productWithTier($this->group);
    CartItem::factory()->forNextRound($this->group)->exact(4)->create(['user_id' => $this->lead->id, 'product_id' => $rice->id]);

    Livewire::withQueryParams(['aus_warenkoerben' => 1])
        ->test(CreateRound::class)
        ->assertSet('data.available_products', [(string) $rice->id]);
});

it('preselects nothing for a round started otherwise', function () {
    CartItem::factory()->forNextRound($this->group)->exact(4)->create(['user_id' => $this->lead->id, 'product_id' => productWithTier($this->group)->id]);

    Livewire::test(CreateRound::class)->assertSet('data.available_products', []);
});
