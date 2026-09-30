<?php

use App\Enums\ProductCategory;
use App\Enums\RoundPhase;
use App\Filament\Resources\Rounds\Pages\CreateRound;
use App\Filament\Resources\Rounds\Pages\ViewRound;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Round;
use App\Services\Catalog\CatalogLayout;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    ['group' => $this->group, 'lead' => $this->lead, 'members' => [$this->member]] = roundScenario(1, RoundPhase::Completed);

    // The suppliers sort the other way round than the categories.
    $this->spirelli = productWithTier($this->group);
    $this->spirelli->update(['name' => 'Spirelli', 'category' => ProductCategory::Pasta]);
    $this->spirelli->supplier->update(['name' => 'Alb-Nudeln']);
    $this->rice = productWithTier($this->group);
    $this->rice->update(['name' => 'Bio-Reis', 'category' => ProductCategory::Grains]);
    $this->rice->supplier->update(['name' => 'Reismühle']);

    actingInGroup($this->lead, $this->group);
});

it('lists the products of the group by supplier and category to pick the range of a round from', function () {
    $foreign = productWithTier(Group::factory()->create());
    $foreign->update(['name' => 'Fremde Linsen']);

    Livewire::test(CreateRound::class)
        ->assertSeeInOrder(['Alb-Nudeln', 'Teigwaren', 'Spirelli', 'Reismühle', 'Getreide', 'Bio-Reis'])
        ->assertDontSee('Fremde Linsen');
});

it('lists the products by category alone once the grouping by supplier is switched off', function () {
    Livewire::test(CreateRound::class)
        ->call('callSchemaComponentMethod', 'form.available_products', 'groupBySupplier', ['bySupplier' => false])
        ->assertSeeInOrder(['Getreide', 'Bio-Reis', 'Teigwaren', 'Spirelli']);

    expect(app(CatalogLayout::class)->groupsBySupplier())->toBeFalse();
});

it('shows the details of a product and puts it into the range from there', function () {
    Livewire::test(CreateRound::class)
        ->mountAction(TestAction::make('showProduct')->schemaComponent('available_products')->arguments(['product' => $this->rice->id]))
        ->assertMountedActionModalSee(['Bio-Reis', 'Reismühle', 'Gebindegrößen', 'Ins Sortiment'])
        ->callMountedAction()
        ->assertSchemaStateSet(['available_products' => [(string) $this->rice->id]]);
});

it('shows no details of a product the group cannot see', function () {
    $foreign = productWithTier(Group::factory()->create());
    $foreign->update(['name' => 'Fremde Linsen']);

    Livewire::test(CreateRound::class)
        ->mountAction(TestAction::make('showProduct')->schemaComponent('available_products')->arguments(['product' => $foreign->id]))
        ->assertMountedActionModalSee('Die Gruppe sieht das Produkt nicht.')
        ->assertMountedActionModalDontSee(['Fremde Linsen', 'Ins Sortiment'])
        ->callMountedAction()
        ->assertSchemaStateSet(['available_products' => []]);
});

it('saves the products picked as the range of the round', function () {
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRound::class)
        ->fillForm([
            'title' => 'Nudelrunde',
            'pickup_location' => 'Bei mir',
            'available_products' => [(string) $this->spirelli->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Round::where('title', 'Nudelrunde')->firstOrFail()->availableProducts->pluck('id')->all())
        ->toBe([$this->spirelli->id]);

    $undoRepeaterFake();
});

it('refuses a product the group cannot see', function () {
    $undoRepeaterFake = Repeater::fake();
    $foreign = productWithTier(Group::factory()->create());

    Livewire::test(CreateRound::class)
        ->fillForm([
            'title' => 'Nudelrunde',
            'pickup_location' => 'Bei mir',
            'available_products' => [(string) $foreign->id],
        ])
        ->call('create')
        ->assertHasFormErrors(['available_products.0' => 'in']);

    expect(Round::where('title', 'Nudelrunde')->exists())->toBeFalse();

    $undoRepeaterFake();
});

it('changes the range of a round with its basics', function () {
    $round = Round::factory()->for($this->group)->inPhase(RoundPhase::Shopping)->create(['lead_user_id' => $this->lead->id]);
    $round->availableProducts()->attach($this->rice->id);

    Livewire::test(ViewRound::class, ['record' => $round->id])
        ->mountAction('editRound')
        ->assertActionDataSet(['available_products' => [(string) $this->rice->id]])
        ->assertMountedActionModalSee(['Getreide', 'Bio-Reis', 'Teigwaren', 'Spirelli'])
        ->setActionData(['available_products' => [(string) $this->spirelli->id]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($round->availableProducts()->pluck('products.id')->all())->toBe([$this->spirelli->id]);
});

it('takes a product out of the range from its details while the basics are changed', function () {
    $round = Round::factory()->for($this->group)->inPhase(RoundPhase::Shopping)->create(['lead_user_id' => $this->lead->id]);
    $round->availableProducts()->attach([$this->rice->id, $this->spirelli->id]);

    Livewire::test(ViewRound::class, ['record' => $round->id])
        ->mountAction('editRound')
        ->mountAction(TestAction::make('showProduct')->schemaComponent('available_products')->arguments(['product' => $this->rice->id]))
        ->assertMountedActionModalSee('Aus dem Sortiment nehmen')
        ->callMountedAction()
        ->assertActionDataSet(['available_products' => [(string) $this->spirelli->id]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($round->availableProducts()->pluck('products.id')->all())->toBe([$this->spirelli->id]);
});

it('shows what the carts for the next round hold per supplier', function () {
    CartItem::factory()->forNextRound($this->group)->exact(4)->create(['user_id' => $this->lead->id, 'product_id' => $this->rice->id]);
    CartItem::factory()->forNextRound($this->group)->exact(3)->create(['user_id' => $this->member->id, 'product_id' => $this->rice->id]);

    Livewire::test(CreateRound::class)
        ->assertSeeInOrder(['Alb-Nudeln', 'Reismühle', 'In den Warenkörben: 1 Produkt von 2 Personen · ≈ 30,00 €', 'Getreide']);
});

it('shows what the carts for the next round hold of a product', function () {
    CartItem::factory()->forNextRound($this->group)->exact(4)->create(['user_id' => $this->lead->id, 'product_id' => $this->rice->id]);

    Livewire::test(CreateRound::class)
        ->assertSee('In den Warenkörben: 4 kg von 1 Person');
});
