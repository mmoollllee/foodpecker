<?php

namespace Database\Seeders;

use App\Enums\GroupRole;
use App\Enums\QuantityMode;
use App\Enums\RoundPhase;
use App\Enums\Visibility;
use App\Enums\VoteValue;
use App\Models\Group;
use App\Models\OrderProposal;
use App\Models\Payment;
use App\Models\PickupDate;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\ProposalItem;
use App\Models\Round;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use App\Models\User;
use App\Services\Estimates\PriceEstimator;
use App\Services\Groups\GroupPackages;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Rounds\CartService;
use App\Services\Rounds\NextRoundItems;
use App\Services\Rounds\PhaseTransitioner;
use App\Services\Rounds\RoundUpDonation;
use App\Services\Rounds\SupplierFeedback;
use App\Services\Rounds\SupplierOrders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Lebensmittelkoop Alb with the history of its orders no. 4 to 6 (July
 * 2024 to May 2025), played through the app the way the coop ran them:
 * carts from its wish lists, the suppliers' answers with the prices the coop
 * paid, the lead's adjusted table, a unanimous vote, payments, the order,
 * the delivery and the pickup — each at its date, so the activity stream,
 * the price history and "Meine Bestellungen" read like the real thing:
 *
 *     php artisan db:seed --class=KoopAlbSeeder
 *
 * Everybody gets exactly the amounts of the spreadsheets and pays the coop's
 * prices, the 2,5 kg bags it arranged with OBEG included (the coop's own
 * package size). The coop charged by the kilogram, though, and took what
 * didn't fit a package from its stock; Foodpecker orders whole packages, so
 * where that happened (12,5 kg penne in no. 5) the rest is left over and
 * paid by all.
 *
 * Members go by their first names (mail <first name>@koop-alb.test,
 * password "password"); János leads, Sebastian moderates. OBEG products come
 * from the public catalog, the coop's other suppliers are its own. Contact
 * data is made up. Only for local development, and only once.
 */
class KoopAlbSeeder extends Seeder
{
    private const SLUG = 'lebensmittelkoop-alb';

    /**
     * The spreadsheets list net prices; everything is food.
     */
    private const VAT = 1.07;

    /**
     * The coop's rule: "Mengen werden angepasst +/- ca. 20 %".
     */
    private const TOLERANCE_PERCENT = 20;

    /**
     * OBEG also repacks sack goods into 2,5 kg bags for the coop, for this
     * surcharge in cents per kg, net — per the coop's spreadsheets; OBEG's
     * price list only knows 10 and 5 kg.
     */
    private const COOP_REPACKING_SURCHARGE = 38;

    /**
     * When each order ran, from the coop's mails and spreadsheets — where a
     * date is missing, the order went out the day after the vote — its
     * markup, split into the lead's fee and 1 % for the association, and
     * whether the members paid OBEG's surcharge for repacking a sack (the
     * spreadsheets show it from no. 6 on).
     *
     * @var array<int, array{start: string, shopping: string, negotiation: string, finalization: string, ordered: string, payment: string, delivered: string, pickups: list<array{0: string, 1: string}>, markup: int, repacking: bool}>
     */
    private const ROUNDS = [
        4 => [
            'start' => '2024-07-14', 'shopping' => '2024-07-28', 'negotiation' => '2024-08-02', 'finalization' => '2024-08-04',
            'ordered' => '2024-08-05', 'payment' => '2024-08-16', 'delivered' => '2024-08-16',
            'pickups' => [['2024-08-17 14:00', '2024-08-17 17:00']],
            'markup' => 10,
            'repacking' => false,
        ],
        5 => [
            'start' => '2024-10-20', 'shopping' => '2024-11-03', 'negotiation' => '2024-11-08', 'finalization' => '2024-11-10',
            'ordered' => '2024-11-11', 'payment' => '2024-11-22', 'delivered' => '2024-11-22',
            'pickups' => [['2024-11-23 14:00', '2024-11-23 17:00']],
            'markup' => 8,
            'repacking' => false,
        ],
        6 => [
            'start' => '2025-04-09', 'shopping' => '2025-04-21', 'negotiation' => '2025-04-25', 'finalization' => '2025-04-27',
            'ordered' => '2025-04-28', 'payment' => '2025-05-15', 'delivered' => '2025-05-14',
            'pickups' => [['2025-05-18 14:00', '2025-05-18 17:00'], ['2025-05-23 14:00', '2025-05-23 18:00'], ['2025-05-24 09:00', '2025-05-24 12:00']],
            'markup' => 10,
            'repacking' => true,
        ],
    ];

    /**
     * What some transferred on top of their share, per the spreadsheet: order => first name => cents.
     *
     * @var array<int, array<string, int>>
     */
    private const ROUND_UPS = [
        6 => ['Jana' => 25500, 'Carina' => 13800],
    ];

    /**
     * The coop's own suppliers: key => [name, website, mail, phone, address, notes].
     *
     * @var array<string, array{0: string, 1: ?string, 2: string, 3: ?string, 4: string, 5: string}>
     */
    private const SUPPLIERS = [
        'soells-hof' => ['Sölls Hof', 'https://soellshof.de', 'sonderbuch@soellshof.de', null, "Wippinger Str. 10\n89143 Blaubeuren", 'Öle und Saaten zum Selbstabholen in Sonderbuch. Rechnung bei Abholung, Menge frei wählbar (1–25 kg).'],
        'lauteracher' => ['Lauteracher Alb-Feld-Früchte', null, 'info@lauteracher.de', null, 'Lauterach', 'Linsen, Buchweizen und Lupinen von der Alb. Zahlung per Lastschrift.'],
        'fairfood' => ['fairfood Freiburg', 'https://b2b.fairfood.bio', 'shop@fairfood.bio', null, "Merzhauser Str. 112\n79100 Freiburg", 'Nüsse und Trockenfrüchte im Mehrweg-Pfandeimer — der Pfand kommt als Gutschrift zurück. Zahlung auf Rechnung.'],
        'alb-gold' => ['ALB-GOLD Teigwaren', 'https://www.alb-gold.de', 'bestellung@alb-gold.de', '+49 7124 92910', "Im Grindel 1\n72818 Trochtelfingen", 'Vorkasse. Bestellformular „Großverbraucher Trocken“ per Mail.'],
    ];

    /**
     * The coop's customer numbers; Sölls Hof is picked up: supplier key => [customer number, self pickup].
     *
     * @var array<string, array{0: ?string, 1: bool}>
     */
    private const ACCOUNTS = [
        'obeg' => ['36217', false],
        'lauteracher' => ['002865', false],
        'alb-gold' => ['111735', false],
        'soells-hof' => [null, true],
    ];

    private Group $group;

    private User $lead;

    /**
     * @var array<string, User> By first name.
     */
    private array $members = [];

    /**
     * @var array<string, Supplier> By key.
     */
    private array $suppliers = [];

    /**
     * @var array<string, Product> By key.
     */
    private array $products = [];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Die Koop-Historie wird nur lokal angelegt (APP_ENV=local). Nichts zu tun.');

            return;
        }

        if (Group::where('slug', self::SLUG)->exists()) {
            $this->command?->warn('Die Lebensmittelkoop Alb gibt es schon. Nichts zu tun.');

            return;
        }

        if (! Supplier::where('slug', 'obeg-hohenlohe')->exists()) {
            $this->call(ObegHohenloheSeeder::class);
        }

        try {
            $this->at('2024-06-02 10:00');
            $this->createGroup();
            $this->createSuppliers();
            $this->createProducts();
            $this->arrangeRepacking();

            foreach (KoopAlbOrders::ORDERS as $number => $order) {
                $this->replay($number, $order);
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->command?->info('   Lebensmittelkoop Alb mit den Bestellungen Nr. 4–6 (Passwort "password"):');
        $this->command?->info('     janos@koop-alb.test      (Owner und Lead)');
        $this->command?->info('     sebastian@koop-alb.test  (Moderator), alle anderen <vorname>@koop-alb.test');
    }

    private function createGroup(): void
    {
        $this->lead = $this->createMember('János', [
            'bank_account_holder' => 'Lebensmittelkoop-Alb',
            'iban' => 'DE02120300000000202051',
        ]);

        $this->group = Group::create([
            'name' => 'Lebensmittelkoop Alb',
            'slug' => self::SLUG,
            'owner_id' => $this->lead->id,
            'description' => 'Sammelbestellung auf der Schwäbischen Alb: Getreide, Nudeln, Öle, Nüsse und Trockenfrüchte direkt beim Großhandel und bei Höfen der Region, abgeholt in Westerheim.',
            'contact_email' => 'koop@koop-alb.test',
        ]);
        $this->group->ensureOwnerMembership();

        foreach (KoopAlbOrders::MEMBERS as $name) {
            $member = $this->members[$name] ?? $this->createMember($name);

            if ($member->isNot($this->lead)) {
                $this->group->members()->syncWithoutDetaching([$member->id => [
                    'role' => ($name === 'Sebastian' ? GroupRole::Moderator : GroupRole::Participant)->value,
                    'joined_at' => now(),
                ]]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMember(string $name, array $attributes = []): User
    {
        return $this->members[$name] = User::factory()->create([
            'first_name' => $name,
            'last_name' => null,
            'name' => $name,
            'email' => Str::slug($name).'@koop-alb.test',
            'postal_code' => '72589',
            'city' => 'Westerheim',
            ...$attributes,
        ]);
    }

    private function createSuppliers(): void
    {
        $this->suppliers['obeg'] = Supplier::where('slug', 'obeg-hohenlohe')->firstOrFail();

        foreach (self::SUPPLIERS as $key => [$name, $website, $mail, $phone, $address, $notes]) {
            $this->suppliers[$key] = Supplier::create([
                'group_id' => $this->group->id,
                'created_by_user_id' => $this->lead->id,
                'visibility' => Visibility::Private,
                'name' => $name,
                'slug' => Str::slug($name),
                'website' => $website,
                'contact_email' => $mail,
                'contact_phone' => $phone,
                'address' => $address,
                'shipping_notes' => $notes,
            ]);
        }

        foreach (self::ACCOUNTS as $key => [$customerNumber, $selfPickup]) {
            SupplierAccount::create([
                'group_id' => $this->group->id,
                'supplier_id' => $this->suppliers[$key]->id,
                'customer_number' => $customerNumber,
                'self_pickup' => $selfPickup,
            ]);
        }
    }

    private function createProducts(): void
    {
        foreach (KoopAlbOrders::OBEG_PRODUCTS as $key => $name) {
            $this->products[$key] = Product::query()
                ->where('supplier_id', $this->suppliers['obeg']->id)
                ->where('name', $name)
                ->with('priceTiers')
                ->firstOrFail();
        }

        foreach (KoopAlbOrders::PRODUCTS as $key => [$supplier, $name, $unit, $portion, $category, $article, $net, $packages]) {
            $product = Product::create([
                'group_id' => $this->group->id,
                'supplier_id' => $this->suppliers[$supplier]->id,
                'created_by_user_id' => $this->lead->id,
                'visibility' => Visibility::Private,
                'name' => $name,
                'slug' => Str::slug($supplier.' '.$name),
                'unit' => $unit,
                'category' => $category,
                'portion_size' => $portion,
            ]);

            foreach ($packages as $index => [$label, $amount]) {
                $product->priceTiers()->create([
                    'label' => $label,
                    'package_amount' => $amount,
                    'price_cents' => (int) round($net * $amount * self::VAT * 100),
                    'article_number' => $article,
                    'sort_order' => $index + 1,
                ]);
            }

            $this->products[$key] = $product->load('priceTiers');
        }
    }

    /**
     * The coop's own size at OBEG: every sack good it orders, repacked into
     * 2,5 kg bags — nobody else sees it.
     */
    private function arrangeRepacking(): void
    {
        foreach (array_keys(KoopAlbOrders::OBEG_PRODUCTS) as $key) {
            $product = $this->products[$key];
            $sack = $product->priceTiers->firstWhere('label', '25 kg Sack');

            if ($sack === null || $product->unitLabel() !== 'kg') {
                continue;
            }

            $netPerKilogram = $sack->price_cents / 100 / self::VAT / 25;

            app(GroupPackages::class)->save($product, $this->group, $this->lead, [[
                'label' => '2,5 kg abgepackt',
                'package_amount' => 2.5,
                'price_cents' => (int) round(($netPerKilogram + self::COOP_REPACKING_SURCHARGE / 100) * 2.5 * self::VAT * 100),
            ]]);

            $product->load('groupPriceTiers');
        }
    }

    /**
     * The coop ordered before carts outlived a round: replaying its orders
     * takes nothing over and puts nothing back into the carts — otherwise
     * the wishes one order didn't fill would turn up in the next one, which
     * the spreadsheets don't have.
     */
    private function withoutNextRound(): NextRoundItems
    {
        return new class(app(CartService::class), app(PriceEstimator::class)) extends NextRoundItems
        {
            public function carryInto(Round $round): int
            {
                return 0;
            }

            public function returnUnordered(Round $round): int
            {
                return 0;
            }

            public function returnAll(Round $round): int
            {
                return 0;
            }
        };
    }

    /**
     * One order from the first wish to the last pickup.
     *
     * @param  array<string, array{net: float, sizes: list<float>, wish: array<string, float>, adjusted: array<string, float>}>  $order
     */
    private function replay(int $number, array $order): void
    {
        $dates = self::ROUNDS[$number];
        $phases = app()->make(PhaseTransitioner::class, ['nextRound' => $this->withoutNextRound()]);
        $workflow = app(ProposalWorkflow::class);

        $this->at($dates['start'].' 09:00');
        $round = Round::create([
            'group_id' => $this->group->id,
            'lead_user_id' => $this->lead->id,
            'title' => "Bestellung Nr. {$number}",
            'phase' => RoundPhase::Draft,
            'description' => 'Aus den Tabellen der Koop übernommen: Wunschmengen, Anpassung und Preise wie damals.',
            'shopping_deadline' => $dates['shopping'],
            'negotiation_deadline' => $dates['negotiation'],
            'finalization_deadline' => $dates['finalization'],
            'payment_deadline' => $dates['payment'],
            'expected_delivery' => $dates['delivered'],
            'pickup_location' => 'Westerheim',
            'lead_fee_percent' => $dates['markup'] - 1,
            'platform_fee_percent' => 1,
            'quantity_tolerance_percent' => self::TOLERANCE_PERCENT,
        ]);
        $round->availableProducts()->sync(array_map(fn (string $key): int => $this->products[$key]->id, array_keys($order)));
        $catalogPortions = $this->weighAsTheCoopDid($order);
        $phases->transition($round, RoundPhase::Shopping, $this->lead);

        $this->fillCarts($round, $order, $dates);

        $this->at(Carbon::parse($dates['shopping'])->addDay()->setTime(8, 0));
        $phases->transition($round->fresh(), RoundPhase::Negotiating, $this->lead);
        $this->answerForSuppliers($round->fresh(), $order, $dates);

        $this->at($dates['negotiation'].' 20:00');
        $this->adjust($round->fresh(), $order);

        $this->at($dates['negotiation'].' 21:00');
        $proposal = $round->fresh()->leadDraft();
        $workflow->publish($proposal, $this->lead);
        $phases->transition($round->fresh(), RoundPhase::Finalizing, $this->lead);
        $this->approve($proposal->fresh(), $dates);

        $this->at($dates['finalization'].' 20:00');
        $workflow->choose($proposal->fresh(), $this->lead);
        $phases->transition($round->fresh(), RoundPhase::Payment, $this->lead);

        $this->at($dates['ordered'].' 10:00');
        $phases->transition($round->fresh(), RoundPhase::Ordering, $this->lead);

        foreach (app(SupplierOrders::class)->suppliersFor($round->fresh()) as $supplier) {
            app(SupplierOrders::class)->markOrdered($round->fresh(), $supplier, $this->lead);
        }

        $this->at($dates['ordered'].' 12:00');
        $phases->transition($round->fresh(), RoundPhase::Delivery, $this->lead);

        $this->pay($round->fresh(), $number, $dates);

        $this->at($dates['delivered'].' 16:00');

        foreach (app(SupplierOrders::class)->suppliersFor($round->fresh()) as $supplier) {
            app(SupplierOrders::class)->markDelivered($round->fresh(), $supplier, $this->lead);
        }

        foreach ($dates['pickups'] as [$from, $until]) {
            PickupDate::create(['round_id' => $round->id, 'scheduled_at' => $from, 'ends_at' => $until, 'location' => 'Westerheim']);
        }

        $this->at($dates['delivered'].' 18:00');
        $phases->transition($round->fresh(), RoundPhase::Pickup, $this->lead);
        $this->pickUp($round->fresh());

        $this->at(Carbon::parse(end($dates['pickups'])[1])->addDay()->setTime(10, 0));
        $phases->transition($round->fresh(), RoundPhase::Completed, $this->lead);

        foreach ($catalogPortions as $key => $portion) {
            $this->setPortion($this->products[$key], $portion);
        }
    }

    /**
     * The coop weighed finer than some catalog products are portioned
     * today — 1,75 kg of quinoa. While the order runs, their portion is as
     * fine as all its amounts; the items keep it.
     *
     * @param  array<string, array{wish: array<string, float>, adjusted: array<string, float>}>  $order
     * @return array<string, float> The catalog's portions to put back, by product key.
     */
    private function weighAsTheCoopDid(array $order): array
    {
        $catalogPortions = [];

        foreach ($order as $key => $row) {
            $product = $this->products[$key];
            $portion = $product->portionSize();

            if ($portion === null) {
                continue;
            }

            $grams = (int) round($portion * 1000);

            foreach ([...array_values($row['wish']), ...array_values($row['adjusted'])] as $quantity) {
                $grams = $this->gcd($grams, (int) round($quantity * 1000));
            }

            if ($grams < (int) round($portion * 1000)) {
                $catalogPortions[$key] = $portion;
                $this->setPortion($product, $grams / 1000);
            }
        }

        return $catalogPortions;
    }

    /**
     * Quietly: a catalog product's history shows no change of its portion.
     */
    private function setPortion(Product $product, float $portion): void
    {
        $product->timestamps = false;
        $product->forceFill(['portion_size' => $portion])->saveQuietly();
        $product->timestamps = true;
    }

    private function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : $this->gcd($b, $a % $b);
    }

    /**
     * Everybody puts their wishes in the cart on one of the shopping days —
     * exactly, as the spreadsheet asked for.
     *
     * @param  array<string, array{net: float, sizes: list<float>, wish: array<string, float>, adjusted: array<string, float>}>  $order
     * @param  array{start: string, shopping: string}  $dates
     */
    private function fillCarts(Round $round, array $order, array $dates): void
    {
        $days = max(1, (int) Carbon::parse($dates['start'])->diffInDays(Carbon::parse($dates['shopping'])));

        foreach (array_values(KoopAlbOrders::MEMBERS) as $index => $name) {
            $this->at(Carbon::parse($dates['start'])->addDays($index % $days)->setTime(19, $index));

            foreach ($order as $key => $row) {
                if (! isset($row['wish'][$name])) {
                    continue;
                }

                $product = $this->products[$key];

                app(CartService::class)->save($round, $this->members[$name], [
                    'product_id' => $product->id,
                    'quantity_mode' => QuantityMode::Exact,
                    'exact_quantity' => (float) $row['wish'][$name],
                    'whole_packages' => false,
                ]);
            }
        }
    }

    /**
     * The lead asks every supplier and enters their answer: the prices the
     * coop paid, no shipping.
     *
     * @param  array<string, array{net: float, sizes: list<float>, wish: array<string, float>, adjusted: array<string, float>}>  $order
     * @param  array{negotiation: string, shopping: string, repacking: bool}  $dates
     */
    private function answerForSuppliers(Round $round, array $order, array $dates): void
    {
        $feedback = app(SupplierFeedback::class);
        $suppliers = $feedback->suppliersFor($round);

        $this->at(Carbon::parse($dates['shopping'])->addDay()->setTime(9, 0));

        foreach ($suppliers as $supplier) {
            $feedback->markInquired($round, $supplier, $this->lead);
        }

        $this->at(Carbon::parse($dates['shopping'])->addDays(3)->min(Carbon::parse($dates['negotiation']))->setTime(18, 0));

        foreach ($suppliers as $supplier) {
            $prices = [];
            $unavailable = [];

            foreach ($order as $key => $row) {
                $product = $this->products[$key];
                $tiers = $product->tiersFor($this->group);
                $quotesAny = $tiers->contains(fn (PriceTier $tier): bool => $this->isQuoted($row['sizes'], $tier));

                if ((int) $product->supplier_id !== (int) $supplier->id) {
                    continue;
                }

                foreach ($tiers as $tier) {
                    // The coop's own suppliers had only the sizes of the round's spreadsheet.
                    if ($product->group_id !== null && ! $this->isQuoted($row['sizes'], $tier)) {
                        $unavailable[$tier->id] = true;
                    } elseif (($price = $this->packagePrice($row, $tier, $quotesAny, $dates['repacking'])) !== null) {
                        $prices[$tier->id] = $price;
                    }
                }
            }

            $feedback->record($round, $supplier, ['shipping_cents' => 0, 'prices' => $prices, 'unavailable' => $unavailable], $this->lead);
        }
    }

    /**
     * What a package cost the coop: the net price per unit of its
     * spreadsheet for the sizes it names — for all of them if the catalog
     * has none of those — and a sack repacked into a smaller bag, with OBEG's
     * surcharge where the members paid it (as the coop charged it in no. 6).
     * Other sizes keep their list price.
     *
     * @param  array{net: float, sizes: list<float>}  $row
     */
    private function packagePrice(array $row, PriceTier $tier, bool $quotesAny, bool $repacking): ?int
    {
        $amount = (float) $tier->package_amount;
        $surcharge = match (true) {
            ! $repacking => 0,
            abs($amount - 2.5) < 0.001 => self::COOP_REPACKING_SURCHARGE,
            default => ObegHohenloheSeeder::REPACKING_SURCHARGES[(int) $amount] ?? null,
        };

        return match (true) {
            $this->isQuoted($row['sizes'], $tier) || ! $quotesAny => (int) round($row['net'] * $amount * self::VAT * 100),
            str_ends_with($tier->label, 'abgepackt') && $surcharge !== null => (int) round(($row['net'] + $surcharge / 100) * $amount * self::VAT * 100),
            default => null,
        };
    }

    /**
     * @param  list<float>  $sizes
     */
    private function isQuoted(array $sizes, PriceTier $tier): bool
    {
        return collect($sizes)->contains(fn (float|int $size): bool => abs((float) $size - (float) $tier->package_amount) < 0.001);
    }

    /**
     * The lead sets the draft to the coop's adjusted table: everybody's
     * amount by hand, rests to people who didn't order, products nobody
     * gets struck.
     *
     * @param  array<string, array{net: float, sizes: list<float>, wish: array<string, float>, adjusted: array<string, float>}>  $order
     */
    private function adjust(Round $round, array $order): void
    {
        $builder = app(ProposalBuilder::class);
        $draft = $round->leadDraft();

        foreach ($order as $key => $row) {
            $product = $this->products[$key];
            $item = $draft->items()->where('product_id', $product->id)->first();
            $shares = [];

            foreach ($row['adjusted'] as $name => $quantity) {
                $shares[$this->members[$name]->id] = (float) $quantity;
            }

            if ($shares === []) {
                if ($item !== null && ! $item->isDropped()) {
                    $builder->setDropped($item, true);
                }

                continue;
            }

            if ($item === null) {
                $item = $builder->addProduct($draft, $product, (int) array_key_first($shares), reset($shares), $this->lead);
            }

            // Shares first, then who gets nothing — otherwise a position everybody else is set to nothing for is struck.
            foreach ($shares as $userId => $quantity) {
                $item = $builder->setAllocation($item, $userId, $quantity, $this->lead);
            }

            foreach ($item->allocations->pluck('user_id')->diff(array_keys($shares)) as $userId) {
                $item = $builder->setAllocation($item, (int) $userId, 0.0, $this->lead);
            }
        }
    }

    /**
     * Everybody agrees to their shares during the vote.
     *
     * @param  array{negotiation: string, finalization: string}  $dates
     */
    private function approve(OrderProposal $proposal, array $dates): void
    {
        $voters = $proposal->items()->with('allocations')->get()
            ->flatMap(fn (ProposalItem $item) => $item->allocations->map(fn ($allocation): array => [$item, (int) $allocation->user_id]))
            ->groupBy(fn (array $vote): int => $vote[1]);
        $hours = max(1, (int) Carbon::parse($dates['negotiation'].' 21:00')->diffInHours(Carbon::parse($dates['finalization'].' 19:00')));

        foreach ($voters->values() as $index => $votes) {
            $this->at(Carbon::parse($dates['negotiation'].' 21:00')->addHours(1 + ($index * 7) % $hours));

            foreach ($votes as [$item, $userId]) {
                app(ProposalWorkflow::class)->vote($item, User::find($userId), VoteValue::Up);
            }
        }
    }

    /**
     * Everybody pays their share between the vote and the deadline; some
     * round up, as the spreadsheet says.
     *
     * @param  array{finalization: string, payment: string}  $dates
     */
    private function pay(Round $round, int $number, array $dates): void
    {
        $firstDay = Carbon::parse($dates['finalization'])->addDay();
        $days = max(1, (int) $firstDay->diffInDays(Carbon::parse($dates['payment'])));
        $names = array_flip(array_map(fn (User $member): int => $member->id, $this->members));

        foreach ($round->payments()->orderBy('id')->get()->values() as $index => $payment) {
            /** @var Payment $payment */
            $name = $names[(int) $payment->user_id];
            $this->at($firstDay->copy()->addDays($index % ($days + 1))->setTime(8 + $index % 12, 15));

            if (($total = self::ROUND_UPS[$number][$name] ?? null) !== null) {
                try {
                    app(RoundUpDonation::class)->apply($payment, $this->members[$name], RoundUpDonation::CUSTOM, $total);
                } catch (ValidationException) {
                    // The app's share came out higher than what was transferred — nothing to round up.
                }
            }

            $payment->fresh()->recordTransfer();
        }
    }

    /**
     * Everybody picks their goods up at one of the dates, in turns.
     */
    private function pickUp(Round $round): void
    {
        $dates = $round->pickupDates()->orderBy('scheduled_at')->get()->values();

        foreach ($round->pickups()->orderBy('id')->get()->values() as $index => $pickup) {
            $date = $dates[$index % $dates->count()];
            $this->at($date->scheduled_at->copy()->addMinutes(10 * intdiv($index, $dates->count())));
            $pickup->update(['pickup_date_id' => $date->id, 'picked_up_at' => now()]);
        }
    }

    private function at(Carbon|string $time): void
    {
        Carbon::setTestNow($time instanceof Carbon ? $time : Carbon::parse($time));
    }
}
