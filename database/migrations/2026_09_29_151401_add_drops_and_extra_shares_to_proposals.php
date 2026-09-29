<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A draft may strike a product for good — it stays in the proposal, so
     * everybody who ordered it decides on dropping it. Amounts set by hand
     * remember who set them: the lead, or the person who topped up a
     * package themselves.
     */
    public function up(): void
    {
        Schema::table('proposal_items', function (Blueprint $table) {
            $table->boolean('is_dropped')->default(false)->after('packages_fixed');
        });

        Schema::table('proposal_allocations', function (Blueprint $table) {
            $table->foreignId('adjusted_by_user_id')->nullable()->after('is_manual')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('proposal_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('adjusted_by_user_id');
        });

        Schema::table('proposal_items', function (Blueprint $table) {
            $table->dropColumn('is_dropped');
        });
    }
};
