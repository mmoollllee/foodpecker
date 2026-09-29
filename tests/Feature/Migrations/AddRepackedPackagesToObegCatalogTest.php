<?php

use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Supplier;

/**
 * Runs the data migration on an OBEG catalog seeded before it existed.
 */
function runRepackingMigration(): void
{
    (require database_path('migrations/2026_09_29_151409_add_repacked_packages_to_obeg_catalog.php'))->up();
}

it('adds the repacked sizes at the sack price plus the surcharge and weighs sack goods to the 100 g', function () {
    $obeg = Supplier::factory()->publicSupplier()->create(['slug' => 'obeg-hohenlohe']);
    $spelt = Product::factory()->create(['supplier_id' => $obeg->id, 'group_id' => null, 'unit' => 'kg', 'portion_size' => 1]);
    PriceTier::factory()->for($spelt)->package(25, 4628, '25 kg Sack')->create(['sort_order' => 1]);

    runRepackingMigration();

    expect($spelt->fresh()->portionSize())->toBe(0.1)
        ->and($spelt->priceTiers()->orderBy('sort_order')->get()->map(fn (PriceTier $tier): array => [$tier->label, (float) $tier->package_amount, $tier->price_cents])->all())
        ->toBe([
            ['25 kg Sack', 25.0, 4628],
            ['10 kg abgepackt', 10.0, 2236],
            ['5 kg abgepackt', 5.0, 1140],
        ]);
});

it('leaves products alone that are not sold by the sack', function () {
    $obeg = Supplier::factory()->publicSupplier()->create(['slug' => 'obeg-hohenlohe']);
    $mustard = Product::factory()->create(['supplier_id' => $obeg->id, 'group_id' => null, 'unit' => 'glas', 'portion_size' => 1]);
    PriceTier::factory()->for($mustard)->package(6, 848, 'Karton 6 × 200 ml')->create();

    runRepackingMigration();

    expect($mustard->fresh()->portionSize())->toBe(1.0)
        ->and($mustard->priceTiers()->count())->toBe(1);
});

it('adds the repacked sizes only once', function () {
    $obeg = Supplier::factory()->publicSupplier()->create(['slug' => 'obeg-hohenlohe']);
    $spelt = Product::factory()->create(['supplier_id' => $obeg->id, 'group_id' => null, 'unit' => 'kg', 'portion_size' => 1]);
    PriceTier::factory()->for($spelt)->package(25, 4628, '25 kg Sack')->create();

    runRepackingMigration();
    runRepackingMigration();

    expect($spelt->priceTiers()->count())->toBe(3);
});
