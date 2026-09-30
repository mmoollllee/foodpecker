<?php

use App\Models\CartItem;
use App\Models\Group;
use App\Models\User;
use App\Services\Groups\GroupMembership;

it('empties the cart for the next round once somebody is no longer a member', function (Closure $part) {
    ['group' => $group, 'lead' => $owner, 'members' => [$anna]] = roundScenario(1);
    $item = CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => productWithTier($group)->id]);

    $part($group, $anna, $owner);

    $this->assertModelMissing($item);
})->with([
    'leaving' => [fn (Group $group, User $member) => app(GroupMembership::class)->leave($group, $member)],
    'removed by the owner' => [fn (Group $group, User $member, User $owner) => app(GroupMembership::class)->remove($group, $member, $owner)],
]);
