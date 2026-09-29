<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A package size only one group can order — e.g. the 2,5 kg bags a
     * coop arranged with its wholesaler. Without a group it is the
     * catalog's, for everybody.
     */
    public function up(): void
    {
        Schema::table('price_tiers', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('product_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('price_tiers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_id');
        });
    }
};
