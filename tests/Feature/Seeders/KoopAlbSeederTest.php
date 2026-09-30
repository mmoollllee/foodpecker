<?php

use App\Enums\PaymentStatus;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Round;
use App\Models\User;
use Database\Seeders\KoopAlbSeeder;

it('plays the coop\'s orders 4 to 6 through to the pickup with the amounts of its adjusted spreadsheets', function () {
    $this->seed(KoopAlbSeeder::class);

    $coop = Group::where('slug', 'lebensmittelkoop-alb')->firstOrFail();
    $rounds = Round::whereBelongsTo($coop)->orderBy('id')->get();
    $sharesOf = fn (string $product): array => $rounds->first()->chosenProposal->items()
        ->whereHas('product', fn ($query) => $query->where('name', $product))
        ->firstOrFail()
        ->allocations()->with('user')->get()
        ->mapWithKeys(fn ($allocation): array => [$allocation->user->first_name => (float) $allocation->quantity])
        ->sortKeys()
        ->all();

    expect($coop->owner->first_name)->toBe('János')
        ->and($coop->members()->count())->toBe(33)
        ->and($rounds->pluck('title')->all())->toBe(['Bestellung Nr. 4', 'Bestellung Nr. 5', 'Bestellung Nr. 6'])
        ->and($rounds->pluck('phase')->unique()->all())->toBe([RoundPhase::Completed])
        ->and(Payment::whereIn('round_id', $rounds->pluck('id'))->where('status', '!=', PaymentStatus::Paid)->exists())->toBeFalse()
        ->and($rounds->last()->phase_changed_at->toDateString())->toBe('2025-05-25')
        // János got the rest without having ordered it; Jana her 1,75 kg as weighed back then, while the catalog stays at 100 g.
        ->and($sharesOf('Langkornreis Vollkorn'))->toBe(['János' => 3.0, 'Renate' => 2.0])
        ->and($sharesOf('Quinoa')['Jana'])->toBe(1.75)
        ->and(Product::whereNull('group_id')->where('name', 'Quinoa')->firstOrFail()->portionSize())->toBe(0.1);

    // The 2,5 kg bags the coop arranged with OBEG make 7,5 kg of pumpkin seeds fit.
    $pumpkinSeeds = $rounds[1]->chosenProposal->items()
        ->whereHas('product', fn ($query) => $query->where('name', 'Kürbiskerne dunkelgrün'))
        ->with(['packages', 'allocations'])
        ->firstOrFail();

    expect($pumpkinSeeds->describePackages())->toBe('1 × 5 kg abgepackt, 1 × 2,5 kg abgepackt')
        ->and($pumpkinSeeds->overhang())->toBe(0.0);

    // Back then carts didn't outlive a round: no order hands wishes it didn't fill on to the next.
    expect($coop->nextRoundItems()->exists())->toBeFalse()
        ->and(CartItem::whereNotNull('carried_over_at')->exists())->toBeFalse();
});

it('leaves the coop alone once it is there', function () {
    Group::factory()->create(['slug' => 'lebensmittelkoop-alb']);

    $this->seed(KoopAlbSeeder::class);

    expect(Round::count())->toBe(0)
        ->and(User::where('email', 'like', '%@koop-alb.test')->exists())->toBeFalse();
});
