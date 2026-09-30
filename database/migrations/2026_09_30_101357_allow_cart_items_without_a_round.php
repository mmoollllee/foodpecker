<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cart item without a round waits for the next one: members put what
     * they need into their cart whenever it comes up, and the next round
     * takes it over when it starts. Every item knows its group, those
     * without a round included. An item carried over into a round remembers
     * when, until its owner has looked at it; one that came back from a
     * round (cancelled, or not ordered) remembers from which.
     */
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedBigInteger('group_id')->nullable()->after('id');
            $table->timestamp('carried_over_at')->nullable()->after('notes');
            $table->foreignId('returned_from_round_id')->nullable()->after('carried_over_at')->constrained('rounds')->nullOnDelete();
        });

        DB::table('cart_items')->update([
            'group_id' => DB::raw('(select rounds.group_id from rounds where rounds.id = cart_items.round_id)'),
        ]);

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['round_id']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedBigInteger('group_id')->nullable(false)->change();
            $table->unsignedBigInteger('round_id')->nullable()->change();
            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
            $table->foreign('round_id')->references('id')->on('rounds')->cascadeOnDelete();
            $table->index(['group_id', 'user_id', 'product_id']);
        });
    }

    /**
     * Items without a round can't exist in the old schema — they are lost.
     */
    public function down(): void
    {
        DB::table('cart_items')->whereNull('round_id')->delete();

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['round_id']);
            $table->dropForeign(['group_id']);
            $table->dropConstrainedForeignId('returned_from_round_id');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropIndex(['group_id', 'user_id', 'product_id']);
            $table->unsignedBigInteger('round_id')->nullable(false)->change();
            $table->foreign('round_id')->references('id')->on('rounds')->cascadeOnDelete();
            $table->dropColumn(['group_id', 'carried_over_at']);
        });
    }
};
