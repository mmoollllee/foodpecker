<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Net repacking surcharge per kilogram, in cents, by package size in kg —
     * as in OBEG's price list.
     *
     * @var array<int, int>
     */
    private const SURCHARGES = [10 => 36, 5 => 40];

    private const VAT_FOOD = 1.07;

    /**
     * Brings an OBEG catalog seeded before in line with the seeder: what
     * comes in a 25 kg sack OBEG also packs in 10 and 5 kg for a surcharge,
     * and goods out of a sack are weighed to the 100 g. Without the catalog
     * (fresh installs, tests) there is nothing to do — the seeder creates it
     * like this right away.
     */
    public function up(): void
    {
        $supplierId = DB::table('suppliers')->where('slug', 'obeg-hohenlohe')->value('id');

        if ($supplierId === null) {
            return;
        }

        $products = DB::table('products')
            ->where('supplier_id', $supplierId)
            ->where('unit', 'kg')
            ->whereNull('deleted_at')
            ->get(['id', 'portion_size']);

        foreach ($products as $product) {
            $tiers = DB::table('price_tiers')->where('product_id', $product->id)->get();
            $sack = $tiers->first(fn (object $tier): bool => $tier->label === '25 kg Sack' && (float) $tier->package_amount === 25.0);

            if ($sack !== null) {
                $sortOrder = (int) $tiers->max('sort_order');

                foreach (self::SURCHARGES as $amount => $surcharge) {
                    $label = $amount.' kg abgepackt';

                    if ($tiers->contains('label', $label)) {
                        continue;
                    }

                    DB::table('price_tiers')->insert([
                        'product_id' => $product->id,
                        'label' => $label,
                        'package_amount' => $amount,
                        'price_cents' => (int) round($sack->price_cents * $amount / 25 + $surcharge * $amount * self::VAT_FOOD),
                        'min_order_packages' => 1,
                        'sort_order' => ++$sortOrder,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $fromSack = $tiers->contains(fn (object $tier): bool => str_contains($tier->label, 'Sack'));

            if ($fromSack && $product->portion_size !== null && (float) $product->portion_size > 0.1) {
                DB::table('products')->where('id', $product->id)->update(['portion_size' => 0.1, 'updated_at' => now()]);
            }
        }
    }

    /**
     * The packages may be ordered by now; they stay.
     */
    public function down(): void {}
};
