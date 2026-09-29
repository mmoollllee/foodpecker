<?php

namespace Database\Seeders;

use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\PickupDate;
use App\Models\Product;
use App\Models\Round;
use App\Models\RoundParticipant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A round in the shopping phase with filled carts, to try out the later
 * phases on top of whatever the local database holds:
 *
 *     php artisan db:seed --class=TestRoundSeeder
 *
 * It takes the biggest group that runs no round right now. The owner leads,
 * every member takes part and orders a few products from a shared pool, so
 * several people want the same product and its packages have to be split.
 * Amounts come in whole portions, every third one as a flexible range. The
 * same database always gets the same carts.
 */
class TestRoundSeeder extends Seeder
{
    /**
     * How many products the members choose from.
     */
    private const POOL_SIZE = 8;

    private Randomizer $random;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Testrunden werden nur lokal angelegt (APP_ENV=local). Nichts zu tun.');

            return;
        }

        $group = Group::query()
            ->whereDoesntHave('rounds', fn (Builder $rounds): Builder => $rounds->running())
            ->withCount('members')
            ->orderByDesc('members_count')
            ->orderBy('id')
            ->first();

        if ($group === null) {
            $this->command?->warn('Jede Gruppe hat schon eine laufende Runde. Nichts zu tun.');

            return;
        }

        $this->random = new Randomizer(new Mt19937($group->id));

        $pool = $this->pick(Product::visibleTo($group)->has('priceTiers')->with('priceTiers')->orderBy('id')->get(), self::POOL_SIZE);

        if ($pool->isEmpty()) {
            $this->command?->warn("{$group->name} kann keine Produkte bestellen. Nichts zu tun.");

            return;
        }

        $round = $this->openRound($group);
        $members = $group->members()->orderBy('users.id')->get();

        foreach ($members as $member) {
            RoundParticipant::create(['round_id' => $round->id, 'user_id' => $member->id]);

            foreach ($this->pick($pool, $this->random->getInt(2, 5)) as $product) {
                $this->fillCart($round, $member, $product);
            }
        }

        $this->command?->info("{$round->title} in {$group->name}: {$members->count()} Mitglieder, {$round->cartItems()->count()} Positionen in den Warenkörben.");
    }

    private function openRound(Group $group): Round
    {
        $deliveryDate = now()->addWeeks(6)->startOfDay();

        $round = Round::create([
            'group_id' => $group->id,
            'lead_user_id' => $group->owner_id,
            'title' => 'Testrunde '.now()->format('d.m.Y'),
            'phase' => RoundPhase::Shopping,
            'description' => 'Zum Ausprobieren: Alle Mitglieder haben schon eingekauft, manche mit flexiblen Mengen.',
            'shopping_deadline' => now()->addWeek(),
            'negotiation_deadline' => now()->addWeeks(2),
            'finalization_deadline' => now()->addWeeks(3),
            'payment_deadline' => now()->addWeeks(4),
            'expected_delivery' => $deliveryDate,
            'pickup_location' => 'Bei '.$group->owner->first_name,
            'lead_fee_percent' => 2.5,
            'platform_fee_percent' => 1.0,
            'phase_changed_at' => now(),
        ]);

        PickupDate::create(['round_id' => $round->id, 'scheduled_at' => $deliveryDate->copy()->addDay()->setTime(18, 0), 'ends_at' => $deliveryDate->copy()->addDay()->setTime(20, 0), 'location' => $round->pickup_location]);
        PickupDate::create(['round_id' => $round->id, 'scheduled_at' => $deliveryDate->copy()->addDays(3)->setTime(11, 0), 'ends_at' => $deliveryDate->copy()->addDays(3)->setTime(13, 0), 'location' => $round->pickup_location]);

        $round->logActivity('phase_changed', ['from' => RoundPhase::Draft->value, 'to' => RoundPhase::Shopping->value], $group->owner);

        return $round;
    }

    /**
     * A product in a member's cart: a few portions of the smallest package
     * — or, for products that go out whole, one to three packages. Every
     * third one is a range up to twice the amount.
     */
    private function fillCart(Round $round, User $member, Product $product): void
    {
        $smallestPackage = (float) $product->priceTiers->min('package_amount');
        $portion = $product->portionSize();

        if ($portion === null) {
            $amount = $smallestPackage * $this->random->getInt(1, 3);
        } else {
            $portionsPerPackage = (int) round($smallestPackage / $portion);
            $amount = round($portion * $this->random->getInt(max(1, intdiv($portionsPerPackage, 20)), max(1, intdiv($portionsPerPackage * 2, 5))), 3);
        }

        $isFlexible = $this->random->getInt(1, 3) === 1;

        CartItem::create([
            'round_id' => $round->id,
            'user_id' => $member->id,
            'product_id' => $product->id,
            'quantity_mode' => $isFlexible ? QuantityMode::Flexible : QuantityMode::Exact,
            'exact_quantity' => $isFlexible ? null : $amount,
            'min_quantity' => $isFlexible ? $amount : null,
            'max_quantity' => $isFlexible ? $amount * 2 : null,
        ]);
    }

    /**
     * Up to the given number of products, drawn at random.
     *
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    private function pick(Collection $products, int $count): Collection
    {
        return new Collection(array_slice($this->random->shuffleArray($products->all()), 0, $count));
    }
}
