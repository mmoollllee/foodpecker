<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An exact wish may opt out of the round's tolerance ("genau diese
     * Menge"), and an exact amount of a product that is weighed out may come
     * in whole, unopened packages ("ganz und ungeöffnet").
     */
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->boolean('exact_only')->default(false)->after('max_quantity');
            $table->boolean('whole_packages')->default(false)->after('exact_only');
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn(['exact_only', 'whole_packages']);
        });
    }
};
