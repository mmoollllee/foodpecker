<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What actually arrived of the final order: per position and per
     * person, with a note — and what everybody gets back for it.
     */
    public function up(): void
    {
        Schema::table('proposal_items', function (Blueprint $table) {
            $table->decimal('delivered_quantity', 12, 3)->nullable()->after('total_price_cents');
            $table->text('delivery_note')->nullable()->after('delivered_quantity');
        });

        Schema::table('proposal_allocations', function (Blueprint $table) {
            $table->decimal('delivered_quantity', 12, 3)->nullable()->after('quantity');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('refund_cents')->default(0)->after('round_up_donation_cents');
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['refund_cents', 'refunded_at']);
        });

        Schema::table('proposal_allocations', function (Blueprint $table) {
            $table->dropColumn('delivered_quantity');
        });

        Schema::table('proposal_items', function (Blueprint $table) {
            $table->dropColumn(['delivered_quantity', 'delivery_note']);
        });
    }
};
