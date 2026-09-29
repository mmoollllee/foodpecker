<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A round may adjust exact wishes by a few percent so the packages add
     * up ("Mengen werden angepasst ±20 %"), and the goods may be delivered
     * somewhere else than where they are picked up.
     */
    public function up(): void
    {
        Schema::table('rounds', function (Blueprint $table) {
            $table->unsignedTinyInteger('quantity_tolerance_percent')->default(0)->after('platform_fee_percent');
            $table->text('delivery_address')->nullable()->after('pickup_location');
        });
    }

    public function down(): void
    {
        Schema::table('rounds', function (Blueprint $table) {
            $table->dropColumn(['quantity_tolerance_percent', 'delivery_address']);
        });
    }
};
