<?php

use App\Enums\RoundPhase;
use App\Filament\Pages\NextRound;
use App\Filament\Resources\Rounds\RoundResource;
use App\Models\CartItem;
use Livewire\Livewire;

it('shows by supplier what the carts hold for the next round, who wants how much and what is left in the package', function () {
    ['group' => $group, 'lead' => $lead, 'members' => [$anna, $ben]] = roundScenario(2, RoundPhase::Completed);
    $rice = productWithTier($group, packageAmount: 10, priceCents: 3000);
    $rice->supplier->update(['name' => 'Reismühle']);
    CartItem::factory()->forNextRound($group)->exact(4)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    CartItem::factory()->forNextRound($group)->flexible(2, 3)->create(['user_id' => $ben->id, 'product_id' => $rice->id]);
    actingInGroup($anna, $group);

    Livewire::test(NextRound::class)
        ->assertSee(['In den Warenkörben: 2 Personen · 2 Artikel · ≈ 30,00 € Warenwert', 'Reismühle', 'Zusammen 6–7 kg', 'noch 3 kg frei'])
        ->assertSeeInOrder(['Du', '4 kg', $ben->first_name, '2–3 kg']);
});

it('lets only those who start rounds start one with what the carts hold', function () {
    ['group' => $group, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Completed);
    CartItem::factory()->forNextRound($group)->exact(4)->create(['user_id' => $anna->id, 'product_id' => productWithTier($group)->id]);

    actingInGroup($anna, $group);
    Livewire::test(NextRound::class)->assertActionHidden('createRound');

    actingInGroup($lead, $group);
    Livewire::test(NextRound::class)->assertActionHasUrl('createRound', RoundResource::getUrl('create', ['aus_warenkoerben' => 1]));
});
