<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supplier may credit something in a round — e.g. the deposit for
     * returned buckets. Like shipping it is recorded once per round and
     * supplier and frozen in every proposal that goes up for a vote.
     */
    public function up(): void
    {
        Schema::table('round_suppliers', function (Blueprint $table) {
            $table->unsignedInteger('credit_cents')->nullable()->after('shipping_cents');
            $table->string('credit_note')->nullable()->after('credit_cents');
        });

        Schema::table('order_proposals', function (Blueprint $table) {
            $table->json('credit_by_supplier')->nullable()->after('shipping_by_supplier');
        });
    }

    public function down(): void
    {
        Schema::table('order_proposals', function (Blueprint $table) {
            $table->dropColumn('credit_by_supplier');
        });

        Schema::table('round_suppliers', function (Blueprint $table) {
            $table->dropColumn(['credit_cents', 'credit_note']);
        });
    }
};
