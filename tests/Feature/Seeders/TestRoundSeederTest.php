<?php

use App\Enums\GroupRole;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Models\User;
use Database\Seeders\TestRoundSeeder;

it('opens a shopping round with carts in whole portions for every member of the biggest idle group', function () {
    roundScenario(members: 5);
    $idle = Group::factory()->create();
    $members = User::factory()->count(2)->create()->each(fn (User $user) => $idle->members()->attach($user->id, ['role' => GroupRole::Participant->value, 'joined_at' => now()]));
    Group::factory()->create();
    $portioned = productWithTier($idle, packageAmount: 25, portion: 0.5);
    $whole = productWithTier($idle, packageAmount: 2, portion: null);

    $this->seed(TestRoundSeeder::class);

    $round = $idle->runningRound();
    $memberIds = $members->pluck('id')->push($idle->owner_id)->sort()->values()->all();
    $remaindersOf = fn (Product $product, float $step): array => $round->cartItems
        ->where('product_id', $product->id)
        ->flatMap(fn (CartItem $item): array => [$item->exact_quantity, $item->min_quantity, $item->max_quantity])
        ->filter()
        ->map(fn (string $amount): float => fmod((float) $amount, $step))
        ->unique()
        ->values()
        ->all();

    expect($round->phase)->toBe(RoundPhase::Shopping);
    expect($round->lead_user_id)->toBe($idle->owner_id);
    expect($round->participants->pluck('user_id')->sort()->values()->all())->toBe($memberIds);
    expect($round->cartItems->pluck('user_id')->unique()->sort()->values()->all())->toBe($memberIds);
    expect($remaindersOf($portioned, 0.5))->toBe([0.0]);
    expect($remaindersOf($whole, 2.0))->toBe([0.0]);
});

it('leaves the rounds alone when every group runs one already', function () {
    roundScenario();

    $this->artisan('db:seed', ['--class' => TestRoundSeeder::class])
        ->expectsOutputToContain('Jede Gruppe hat schon eine laufende Runde')
        ->assertSuccessful();

    expect(Round::count())->toBe(1);
});
