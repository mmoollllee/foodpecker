<?php

use App\Enums\ProductCategory;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Models\User;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);

    $this->marie = User::where('email', 'marie@foodpecker.test')->firstOrFail();
    $this->group = Group::where('slug', 'speisekammer-schoeneberg')->firstOrFail();
    $this->polenta = Product::where('slug', 'bio-polenta-grob')->firstOrFail();
});

it('narrows the catalog of a new round down to a category and picks what it shows', function () {
    $this->actingAs($this->marie);
    $pasta = Product::visibleTo($this->group)->where('category', ProductCategory::Pasta)->orderBy('products.id')->pluck('products.id')->all();

    $page = visit('/g/speisekammer-schoeneberg/rounds/create')
        ->fill('input[id$="title"]', 'Nudelrunde')
        ->press('Weiter')
        ->click('button[aria-pressed]:has-text("Teigwaren")');

    $page->assertSee('Spirelli aus Hartweizen')
        ->assertDontSee('Bio Polenta grob')
        ->press('Angezeigte auswählen')
        ->assertSee(count($pasta).' von ')
        ->press('Weiter')
        ->press('Weiter')
        ->fill('textarea[id$="pickup_location"]', 'Bei Marie')
        ->click('button:has-text("Erstellen")')
        ->waitForText('Nudelrunde')
        ->assertNoJavaScriptErrors();

    expect(Round::where('title', 'Nudelrunde')->firstOrFail()->availableProducts()->orderBy('products.id')->pluck('products.id')->all())
        ->toBe($pasta);
});

it('opens the details of a product in the catalog of a new round, picks a supplier and groups by category on request', function () {
    $this->actingAs($this->marie);
    $supplier = $this->polenta->supplier->name;
    $fromSupplier = Product::visibleTo($this->group)->where('supplier_id', $this->polenta->supplier_id)->count();
    $tile = '[wire\\:key$=".products.'.$this->polenta->id.'"]';

    $page = visit('/g/speisekammer-schoeneberg/rounds/create')
        ->fill('input[id$="title"]', 'Polentarunde')
        ->press('Weiter');

    $page->assertVisible('h3:has-text("'.$supplier.'")')
        ->click($tile.' button:has-text("Details")')
        ->assertSee('Gebindegrößen')
        ->assertNotChecked($tile.' input[type="checkbox"]')
        ->click('button:has-text("Ins Sortiment")')
        ->waitForEvent('networkidle')
        ->assertChecked($tile.' input[type="checkbox"]')
        ->assertSee('1 von '.$fromSupplier.' ausgewählt')
        ->click('div:has(> div > h3:has-text("'.$supplier.'")) button:has-text("Alle auswählen")')
        ->assertSee($fromSupplier.' von '.$fromSupplier.' ausgewählt')
        ->click('label:has-text("Nach Lieferant gruppieren")')
        ->waitForEvent('networkidle')
        ->assertMissing('h3:has-text("'.$supplier.'")')
        ->assertChecked($tile.' input[type="checkbox"]')
        ->assertNoJavaScriptErrors();
});

it('filters the catalog of the cart by category', function () {
    Round::where('title', 'Frühjahr-Bestellung 2026')->update(['phase' => 'shopping']);
    $this->actingAs($this->marie);

    $page = visit('/g/speisekammer-schoeneberg/my-cart')
        ->assertVisible('[wire\:key="product-'.$this->polenta->id.'"]')
        ->click('button[aria-pressed]:has-text("Teigwaren")')
        ->waitForEvent('networkidle');

    $page->assertQueryStringHas('category', 'pasta')
        ->assertMissing('[wire\:key="product-'.$this->polenta->id.'"]')
        ->assertSee('Spirelli aus Hartweizen')
        ->assertNoJavaScriptErrors();
});
